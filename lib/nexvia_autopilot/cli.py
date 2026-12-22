"""CLI entrypoint for Nexvia Smart Autopilot (`bin/v-autopilot`)."""

from __future__ import annotations

import argparse
import json
import subprocess
import sys
import syslog
from pathlib import Path
from typing import Any, Dict, List

from .analytics import build_analytics
from .correlator import build_unified_status, correlate_and_react
from .digest import run_digest
from .edge_rate import tick as edge_rate_tick
from .executor import (
    approve_queued_action,
    dispatch_action,
    notify_unified,
    reject_queued_action,
    rollback_recorded_action,
)
from .jobs import JOB_GROUPS, list_jobs, run_job, start_job
from .policy import (
    MODULE_META,
    VALID_MODES,
    file_lock,
    get_hestia_dir,
    get_module_mode,
    load_policy,
    save_policy,
    set_global_enabled,
    set_module_mode,
)
from .store import (
    clear_attack_lock,
    is_under_attack,
    list_actions,
    list_approvals,
    list_incidents,
    reset_circuit_breaker,
    resolve_incident,
)


def _run_sub_engine(script_name: str, args: List[str], timeout: int = 120, dry_run: bool = False) -> Dict[str, Any]:
    script = get_hestia_dir() / "bin" / script_name
    if not script.exists():
        return {"script": script_name, "status": "missing"}
    if dry_run:
        return {"script": script_name, "status": "dry_run", "cmd": [str(script), *args]}
    try:
        res = subprocess.run(
            [str(script), *args],
            capture_output=True,
            text=True,
            timeout=timeout,
            check=False,
        )
        if script_name == "v-ddos-guard" and res.returncode == 75:
            return {"script": script_name, "rc": 75, "status": "skipped", "reason": "already_running"}
        return {
            "script": script_name,
            "rc": res.returncode,
            "status": "ok" if res.returncode == 0 else "error",
            "output": (res.stdout or res.stderr or "").strip()[:400],
        }
    except subprocess.TimeoutExpired:
        return {"script": script_name, "rc": 124, "status": "timeout"}
    except Exception as exc:
        return {"script": script_name, "rc": 1, "status": "error", "output": str(exc)}


def run_cycle(cycle: str = "normal", dry_run: bool = False) -> Dict[str, Any]:
    """Master orchestrated cycle executed from /etc/cron.d/nexvia-autopilot with single flock."""
    with file_lock(f"cycle_{cycle}", blocking=False) as acquired:
        if not acquired:
            return {"status": "skipped", "reason": "another_cycle_running"}

        pol = load_policy()
        if not pol.get("enabled", True):
            return {"status": "disabled"}

        ran: List[Dict[str, Any]] = []

        # Fast cycle (every 1 min): DDoS Guard + cross-module correlation (WAF auto-ban + attack locks)
        if cycle in ("fast", "normal", "deep"):
            if get_module_mode("ddos", pol) != "off":
                ddos_args = ["--run"]
                if get_module_mode("ddos", pol) == "observe":
                    ddos_args.append("--dry-run")
                ran.append(_run_sub_engine("v-ddos-guard", ddos_args, timeout=45, dry_run=dry_run))

        # Normal cycle (every 5 min): Self-Healing + Smart Resource Governance
        if cycle in ("normal", "deep"):
            if get_module_mode("healing", pol) != "off":
                heal_args = []
                if get_module_mode("healing", pol) == "observe":
                    heal_args.append("observe")
                ran.append(_run_sub_engine("v-monitor-sys-healing", heal_args, timeout=90, dry_run=dry_run))

            if get_module_mode("resources", pol) != "off":
                res_args = []
                if get_module_mode("resources", pol) == "observe":
                    res_args.append("--dry-run")
                ran.append(_run_sub_engine("v-tune-sys-resources", res_args, timeout=90, dry_run=dry_run))

            dom_args = ["json"]
            if dry_run or get_module_mode("healing", pol) == "observe":
                dom_args.append("--no-notify")
            ran.append(_run_sub_engine("v-check-sys-domains", dom_args, timeout=90, dry_run=dry_run))

        # Deep cycle (hourly / daily): Anomaly collect (completed prev hour) + detect, SSL/CVE checks
        if cycle == "deep":
            if get_module_mode("anomalies", pol) != "off":
                anom_thresh = str(pol.get("safety", {}).get("anomaly_mad_threshold", 3.5))
                ran.append(_run_sub_engine("v-collect-domain-metrics", ["all", "prev"], timeout=120, dry_run=dry_run))
                ran.append(_run_sub_engine("v-detect-domain-anomalies", ["all", anom_thresh], timeout=120, dry_run=dry_run))
            if get_module_mode("maintenance", pol) != "off":
                ran.append(_run_sub_engine("v-check-sys-certs", ["json"], timeout=60, dry_run=dry_run))
                ran.append(_run_sub_engine("v-check-sys-cves", ["json"], timeout=90, dry_run=dry_run))

        corr = correlate_and_react(dry_run=dry_run)
        return {
            "status": "ok",
            "cycle": cycle,
            "dry_run": dry_run,
            "engines": ran,
            "correlation": corr,
        }


def _build_parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(prog="v-autopilot", description="Nexvia Smart Autopilot CLI")
    sub = p.add_subparsers(dest="cmd", required=True)

    sp_status = sub.add_parser("status", help="Return unified Autopilot status snapshot")
    sp_status.add_argument("format", nargs="?", default="json", choices=["json", "plain"])

    sp_edge = sub.add_parser("edge-rate", help="Maintain temporary Cloudflare rate limits")
    sp_edge.add_argument("--dry-run", action="store_true")

    sp_run = sub.add_parser("run", help="Run orchestrated Autopilot cycle")
    sp_run.add_argument("--cycle", default="normal", choices=["fast", "normal", "deep"])
    sp_run.add_argument("--dry-run", action="store_true")

    sp_corr = sub.add_parser("correlate", help="Run cross-module correlation only")
    sp_corr.add_argument("--dry-run", action="store_true")

    sp_pol = sub.add_parser("policy", help="Get or update Autopilot policy")
    sp_pol.add_argument("action", choices=["get", "set-module", "set-global", "set-safety"])
    sp_pol.add_argument("arg1", nargs="?")
    sp_pol.add_argument("arg2", nargs="?")

    sp_app = sub.add_parser("approve", help="Approve and execute a queued action")
    sp_app.add_argument("approval_id")
    sp_app.add_argument("--actor", default="admin")
    sp_app.add_argument("--dry-run", action="store_true")

    sp_rej = sub.add_parser("reject", help="Reject a queued action")
    sp_rej.add_argument("approval_id")
    sp_rej.add_argument("--actor", default="admin")
    sp_rej.add_argument("--reason", default="")

    sp_rb = sub.add_parser("rollback", help="Roll back a previously applied action")
    sp_rb.add_argument("action_id")
    sp_rb.add_argument("--actor", default="admin")
    sp_rb.add_argument("--dry-run", action="store_true")

    sp_inc = sub.add_parser("resolve-incident", help="Mark correlated incident resolved")
    sp_inc.add_argument("incident_id")
    sp_inc.add_argument("--actor", default="admin")

    sp_brk = sub.add_parser("breaker-reset", help="Reset a circuit breaker (or all)")
    sp_brk.add_argument("key", nargs="?", default="")

    sp_lock = sub.add_parser("attack-lock", help="Query or clear attack locks")
    sp_lock.add_argument("action", choices=["check", "clear"])
    sp_lock.add_argument("target", nargs="?", default="")

    sp_disp = sub.add_parser("dispatch", help="Route a catalog action through Autopilot policy")
    sp_disp.add_argument("--module", required=True)
    sp_disp.add_argument("--action-type", required=True)
    sp_disp.add_argument("--target", required=True)
    sp_disp.add_argument("--title", required=True)
    sp_disp.add_argument("--summary", required=True)
    sp_disp.add_argument("--payload", default="{}")
    sp_disp.add_argument("--rollback", default="")
    sp_disp.add_argument("--severity", default="warning")
    sp_disp.add_argument("--reason", default="")
    sp_disp.add_argument("--breaker-key", default="")
    sp_disp.add_argument("--dry-run", action="store_true")

    sp_not = sub.add_parser("notify", help="Send unified notification across configured channels")
    sp_not.add_argument("level")
    sp_not.add_argument("title")
    sp_not.add_argument("message")
    sp_not.add_argument("--tag", default="autopilot")

    sp_job = sub.add_parser("job", help="Start a tracked panel operation")
    sp_worker = sub.add_parser("job-worker")
    for job_parser in (sp_job, sp_worker):
        job_parser.add_argument("name", choices=JOB_GROUPS)
        if job_parser is sp_worker:
            job_parser.add_argument("id")
        job_parser.add_argument("cycle", choices=["fast", "normal", "deep"])
        job_parser.add_argument("first", choices=["0", "1"])
        job_parser.add_argument("second", choices=["0", "1"])

    sp_digest = sub.add_parser("digest", help="Send the daily administrator summary")
    sp_digest.add_argument("--dry-run", action="store_true")

    sp_ana = sub.add_parser("analytics", help="Return global or per-domain statistical analytics JSON")
    sp_ana.add_argument("--domain", default="all")
    sp_ana.add_argument("--period", default="24h", choices=["1h", "24h", "7d", "30d"])

    return p


def main(argv: List[str] | None = None) -> int:
    parser = _build_parser()
    args = parser.parse_args(argv)

    try:
        if args.cmd == "status":
            snap = build_unified_status()
            snap["jobs"] = list_jobs()
            if args.format == "plain":
                print(
                    f"Health={snap['scores']['health_score']} "
                    f"Shield={snap['scores']['shield_score']} "
                    f"Pending={snap['counts']['pending_approvals']} "
                    f"Incidents={snap['counts']['active_incidents']}"
                )
            else:
                print(json.dumps(snap, ensure_ascii=False))
            return 0

        if args.cmd == "edge-rate":
            for event in edge_rate_tick(dry_run=args.dry_run):
                print(json.dumps(event, ensure_ascii=False))
            return 0

        if args.cmd == "run":
            res = run_cycle(cycle=args.cycle, dry_run=args.dry_run)
            if not args.dry_run:
                engines = [
                    {key: engine[key] for key in ("script", "status", "rc", "reason") if key in engine}
                    for engine in res.get("engines", [])
                ]
                syslog.openlog("nexvia-autopilot")
                syslog.syslog(json.dumps({
                    "cycle": args.cycle, "status": res["status"], "reason": res.get("reason"), "engines": engines,
                }))
            print(json.dumps(res, ensure_ascii=False))
            return 0

        if args.cmd == "correlate":
            res = correlate_and_react(dry_run=args.dry_run)
            print(json.dumps(res, ensure_ascii=False))
            return 0

        if args.cmd == "policy":
            if args.action == "get":
                print(json.dumps(load_policy(), ensure_ascii=False))
                return 0
            if args.action == "set-module":
                if not args.arg1 or not args.arg2:
                    raise ValueError("Usage: policy set-module <module> <mode>")
                updated = set_module_mode(args.arg1, args.arg2)
                print(json.dumps(updated, ensure_ascii=False))
                return 0
            if args.action == "set-global":
                enabled = str(args.arg1).lower() in ("1", "true", "yes", "on", "enabled")
                updated = set_global_enabled(enabled)
                print(json.dumps(updated, ensure_ascii=False))
                return 0
            if args.action == "set-safety":
                if not args.arg1:
                    raise ValueError("Usage: policy set-safety '<json>'")
                patch = json.loads(args.arg1)
                pol = load_policy()
                pol["safety"].update(patch)
                updated = save_policy(pol)
                print(json.dumps(updated, ensure_ascii=False))
                return 0

        if args.cmd == "approve":
            res = approve_queued_action(args.approval_id, actor=args.actor, dry_run=args.dry_run)
            print(json.dumps(res, ensure_ascii=False))
            return 0 if res.get("rc", 0) == 0 else 1

        if args.cmd == "reject":
            res = reject_queued_action(args.approval_id, actor=args.actor, reason=args.reason)
            print(json.dumps(res, ensure_ascii=False))
            return 0

        if args.cmd == "rollback":
            res = rollback_recorded_action(args.action_id, actor=args.actor, dry_run=args.dry_run)
            print(json.dumps(res, ensure_ascii=False))
            return 0 if res.get("rc", 0) == 0 else 1

        if args.cmd == "resolve-incident":
            res = resolve_incident(args.incident_id, actor=args.actor)
            if not res:
                raise ValueError(f"Incident not found: {args.incident_id}")
            print(json.dumps(res, ensure_ascii=False))
            return 0

        if args.cmd == "breaker-reset":
            res = reset_circuit_breaker(args.key or None)
            print(json.dumps(res, ensure_ascii=False))
            return 0

        if args.cmd == "attack-lock":
            if args.action == "check":
                locked = is_under_attack(args.target or None)
                print("yes" if locked else "no")
                return 0
            clear_attack_lock(args.target or None)
            print(json.dumps({"cleared": args.target or "all"}))
            return 0

        if args.cmd == "dispatch":
            payload = json.loads(args.payload or "{}")
            rb = json.loads(args.rollback) if args.rollback else None
            res = dispatch_action(
                module=args.module,
                action_type=args.action_type,
                target=args.target,
                title=args.title,
                summary=args.summary,
                payload=payload,
                rollback_spec=rb,
                severity=args.severity,
                reason=args.reason,
                dry_run=args.dry_run,
                breaker_key=args.breaker_key or None,
            )
            print(json.dumps(res, ensure_ascii=False))
            return 0

        if args.cmd == "notify":
            res = notify_unified(
                args.level, args.title, args.message, event_tag=args.tag,
                email=args.tag != "anomalies" or args.level.lower() == "critical",
            )
            print(json.dumps(res, ensure_ascii=False))
            return 0

        if args.cmd == "job":
            job = start_job(args.name, [args.cycle, args.first, args.second])
            print(json.dumps(job, ensure_ascii=False))
            return 1 if job["status"] == "failed" else 0

        if args.cmd == "job-worker":
            run_job(args.name, args.id, [args.cycle, args.first, args.second])
            return 0

        if args.cmd == "digest":
            result = run_digest(dry_run=args.dry_run)
            print(json.dumps(result, ensure_ascii=False))
            return 1 if result["status"] == "failed" else 0

        if args.cmd == "analytics":
            res = build_analytics(domain=args.domain, period=args.period)
            print(json.dumps(res, ensure_ascii=False))
            return 0

    except Exception as exc:
        print(json.dumps({"error": str(exc)}, ensure_ascii=False), file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
