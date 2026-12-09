"""Track manual Autopilot jobs independently of the panel session."""

import json
import subprocess
import sys
import time
from uuid import uuid4

from .policy import atomic_write_json, file_lock, get_hestia_dir, get_state_dir, read_json

JOB_GROUPS = {
    "cycle": "cycle",
    "aide_setup": "aide",
    "aide_check": "aide",
    "aide_rebaseline": "aide",
    "cve": "cve",
    "maintenance": "maintenance",
}
JOB_TIMEOUT = 3700


def list_jobs() -> list[dict]:
    jobs = []
    for group in dict.fromkeys(JOB_GROUPS.values()):
        path = get_state_dir() / f"job-{group}.json"
        job = read_json(path, {})
        if job:
            if job["status"] in ("queued", "running") and time.time() - job["started_at"] > JOB_TIMEOUT + 60:
                job["status"] = "failed"
            jobs.append(job)
    return sorted(jobs, key=lambda job: job["started_at"], reverse=True)


def start_job(name: str, options: list[str]) -> dict:
    group = JOB_GROUPS[name]
    path = get_state_dir() / f"job-{group}.json"
    with file_lock(f"job-{group}"):
        current = read_json(path, {})
        now = int(time.time())
        if current.get("status") in ("queued", "running") and now - current["started_at"] < JOB_TIMEOUT + 60:
            return {"status": "busy", "name": current["name"]}

        job = {"status": "queued", "name": name, "started_at": now, "id": uuid4().hex}
        atomic_write_json(path, job)
        try:
            subprocess.Popen(
                [sys.executable, "-m", "nexvia_autopilot.cli", "job-worker", name, job["id"], *options],
                stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                start_new_session=True,
            )
        except OSError:
            job["status"] = "failed"
            atomic_write_json(path, job)
        return job


def run_job(name: str, job_id: str, options: list[str]) -> None:
    group = JOB_GROUPS[name]
    path = get_state_dir() / f"job-{group}.json"
    with file_lock(f"job-{group}"):
        job = read_json(path, {})
        if job.get("id") != job_id or job.get("status") != "queued":
            return
        job["status"] = "running"
        atomic_write_json(path, job)

    cycle, first, second = options
    commands = {
        "cycle": ["v-autopilot", "run", "--cycle", cycle] + (["--dry-run"] if first == "1" else []),
        "aide_setup": ["v-add-sys-aide"],
        "aide_check": ["v-run-sys-aide-check"],
        "aide_rebaseline": ["v-add-sys-aide", "reinit"],
        "cve": ["v-check-sys-cves", *(["--update"] if first == "1" else []), "json"],
        "maintenance": ["v-run-sys-maintenance", *(["--security-updates"] if first == "1" else []),
                        *(["--skip-cache-purge"] if second == "1" else []), "json"],
    }
    executable, *args = commands[name]
    try:
        result = subprocess.run(
            [str(get_hestia_dir() / "bin" / executable), *args],
            capture_output=True, text=True, timeout=JOB_TIMEOUT, check=False,
        )
        status = "failed" if result.returncode else "completed"
        if group == "aide" and result.returncode == 75:
            status = "skipped"
        if name == "cycle" and not result.returncode:
            data = json.loads(result.stdout)
            job["engines"] = [
                {key: engine[key] for key in ("script", "status", "rc", "reason") if key in engine}
                for engine in data.get("engines", [])
            ]
            if data.get("reason"):
                job["reason"] = data["reason"]
            if data.get("status") in ("disabled", "skipped"):
                status = data["status"]
            elif any(engine["status"] in ("error", "missing", "timeout") for engine in data.get("engines", [])):
                status = "partial"
        job["status"] = status
        job["exit_code"] = result.returncode
    except subprocess.TimeoutExpired:
        job["status"] = "timed_out"
    except (OSError, ValueError):
        job["status"] = "failed"
    job["finished_at"] = int(time.time())
    with file_lock(f"job-{group}"):
        if read_json(path, {}).get("id") == job_id:
            atomic_write_json(path, job)
