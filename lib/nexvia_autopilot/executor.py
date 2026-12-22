"""Safe catalog-based action & rollback executor + unified notification router."""

from __future__ import annotations

import ipaddress
import json
import os
import re
import shutil
import subprocess
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

from .policy import get_hestia_dir, get_module_mode, load_policy
from .store import (
    check_circuit_breaker,
    enqueue_approval,
    get_action,
    get_approval,
    mark_action_rolled_back,
    record_action,
    record_breaker_event,
    update_approval,
)

DOMAIN_RE = re.compile(r"^[a-zA-Z0-9][a-zA-Z0-9._-]{0,252}$")
USER_RE = re.compile(r"^[a-zA-Z0-9_.-]{1,64}$")
SERVICE_RE = re.compile(r"^[a-zA-Z0-9_.@-]{1,96}$")
WAF_MODES = ("off", "detect", "block", "aggressive")

SEVERITY_RANK = {"info": 0, "low": 1, "warning": 2, "medium": 2, "high": 3, "critical": 4}


def _hestia_bin(name: str) -> str:
    return str(get_hestia_dir() / "bin" / name)


def _run_cmd(argv: List[str], timeout: int = 60, dry_run: bool = False) -> Tuple[int, str]:
    if dry_run:
        return 0, f"[dry-run] {' '.join(argv)}"
    if not Path(argv[0]).exists() and not shutil.which(argv[0]):
        return 127, f"Command not found: {argv[0]}"
    try:
        res = subprocess.run(
            argv,
            capture_output=True,
            text=True,
            timeout=timeout,
            check=False,
        )
        out = (res.stdout or "") + ("\n" + res.stderr if res.stderr else "")
        return res.returncode, out.strip()
    except subprocess.TimeoutExpired:
        return 124, f"Command timed out after {timeout}s: {argv[0]}"
    except Exception as exc:
        return 1, str(exc)


def _validate_user(user: str) -> str:
    if not USER_RE.match(user or ""):
        raise ValueError(f"Invalid user: {user}")
    return user


def _validate_domain(domain: str) -> str:
    if not DOMAIN_RE.match(domain or ""):
        raise ValueError(f"Invalid domain: {domain}")
    return domain


def _validate_ip(ip_str: str) -> str:
    # Accept single IP or CIDR
    if "/" in ip_str:
        ipaddress.ip_network(ip_str, strict=False)
    else:
        ipaddress.ip_address(ip_str)
    return ip_str


def notify_unified(
    level: str,
    title: str,
    message: str,
    event_tag: str = "autopilot",
    extra: Optional[Dict[str, Any]] = None,
    dry_run: bool = False,
    email: bool = True,
) -> Dict[str, Any]:
    """Send notifications through all configured channels respecting policy severity floor."""
    pol = load_policy()
    min_level = str(pol.get("safety", {}).get("notify_min_severity", "warning")).lower()
    lvl = level.lower()
    if SEVERITY_RANK.get(lvl, 1) < SEVERITY_RANK.get(min_level, 2):
        return {"sent": False, "reason": f"below_threshold({lvl} < {min_level})"}

    results: Dict[str, Any] = {"sent": True, "channels": {}}
    # 1. External chat/webhook channels (Telegram/Discord/Slack/Webhook)
    rc_ch, out_ch = _run_cmd(
        [_hestia_bin("v-notify-sys-channel"), message, "all", title],
        timeout=20,
        dry_run=dry_run,
    )
    results["channels"]["webhook_chat"] = {"rc": rc_ch, "output": out_ch[:200]}

    # 2. System email mailer
    if email:
        email_level = "critical" if lvl in ("critical", "high") else ("warning" if lvl in ("warning", "medium") else "info")
        rc_em, out_em = _run_cmd(
            [
                _hestia_bin("v-send-sys-notification"),
                title,
                message,
                email_level,
                "",
                event_tag,
                json.dumps(extra or {}, ensure_ascii=False),
            ],
            timeout=25,
            dry_run=dry_run,
        )
        results["channels"]["email"] = {"rc": rc_em, "output": out_em[:200]}

    # 3. Panel bell notification for admin
    panel_type = "error" if lvl in ("critical", "high") else ("warning" if lvl in ("warning", "medium") else "info")
    rc_ui, out_ui = _run_cmd(
        [_hestia_bin("v-add-user-notification"), "admin", title, message[:400], panel_type],
        timeout=15,
        dry_run=dry_run,
    )
    results["channels"]["panel"] = {"rc": rc_ui, "output": out_ui[:200]}
    return results


def _restore_quarantined_file(payload: Dict[str, Any], dry_run: bool = False) -> Tuple[int, str]:
    """Restore a file from /home/<user>/quarantine/<domain>/... using stored manifest metadata."""
    user = _validate_user(str(payload.get("user", "")))
    domain = _validate_domain(str(payload.get("domain", "")))
    quarantine_path = Path(str(payload.get("quarantine_path", ""))).resolve()
    original_path = Path(str(payload.get("original_path", ""))).resolve()

    home_root = Path(f"/home/{user}").resolve()
    q_root = (home_root / "quarantine" / domain).resolve()
    web_root = (home_root / "web" / domain).resolve()

    if not str(quarantine_path).startswith(str(q_root) + os.sep):
        return 1, "Quarantine path outside user domain quarantine root"
    if not str(original_path).startswith(str(web_root) + os.sep):
        return 1, "Original path outside user domain web root"
    if dry_run:
        return 0, f"[dry-run] restore {quarantine_path} -> {original_path}"
    if not quarantine_path.exists():
        return 1, f"Quarantined file not found: {quarantine_path}"

    # Written with the customer's own privileges: the file stays theirs, and a folder
    # replaced by a symlink meanwhile cannot lead a root process to a system file.
    with quarantine_path.open("rb") as source:
        res = subprocess.run(
            ["runuser", "-u", user, "--", "sh", "-c",
             'umask 022; mkdir -p -- "$(dirname -- "$1")" && cat > "$1"', "sh", str(original_path)],
            stdin=source, capture_output=True, text=True, timeout=60, check=False,
        )
    if res.returncode != 0:
        return 1, f"Could not restore {original_path}: {res.stderr.strip()[:200]}"
    quarantine_path.unlink(missing_ok=True)
    return 0, f"Restored {original_path} from quarantine"


def execute_catalog_action(
    action_type: str,
    payload: Dict[str, Any],
    dry_run: bool = False,
) -> Tuple[int, str]:
    """Execute ONLY strictly validated whitelisted catalog actions (never arbitrary shell)."""
    if action_type == "waf_mode":
        user = _validate_user(str(payload.get("user", "")))
        domain = _validate_domain(str(payload.get("domain", "")))
        mode = str(payload.get("mode", "block")).lower()
        if mode not in WAF_MODES:
            raise ValueError(f"Invalid WAF mode: {mode}")
        return _run_cmd(
            [_hestia_bin("v-add-web-domain-waf"), user, domain, mode, "yes"],
            timeout=30,
            dry_run=dry_run,
        )

    if action_type == "firewall_ban":
        ip = _validate_ip(str(payload.get("ip", "")))
        chain = str(payload.get("chain", "WEB")).upper()
        if not re.match(r"^[A-Z0-9_-]{1,32}$", chain):
            raise ValueError(f"Invalid chain: {chain}")
        return _run_cmd(
            [_hestia_bin("v-add-firewall-ban"), ip, chain],
            timeout=20,
            dry_run=dry_run,
        )

    if action_type == "firewall_unban":
        ip = _validate_ip(str(payload.get("ip", "")))
        chain = str(payload.get("chain", "WEB")).upper()
        if not re.match(r"^[A-Z0-9_-]{1,32}$", chain):
            raise ValueError(f"Invalid chain: {chain}")
        return _run_cmd(
            [_hestia_bin("v-delete-firewall-ban"), ip, chain],
            timeout=20,
            dry_run=dry_run,
        )

    if action_type == "quarantine_malware":
        user = _validate_user(str(payload.get("user", "")))
        domain = _validate_domain(str(payload.get("domain", "")))
        return _run_cmd(
            [_hestia_bin("v-scan-web-domain-malware"), user, domain, "yes", "json"],
            timeout=120,
            dry_run=dry_run,
        )

    if action_type == "restore_malware":
        return _restore_quarantined_file(payload, dry_run=dry_run)

    if action_type == "apply_sql_index":
        user = _validate_user(str(payload.get("user", "")))
        database = str(payload.get("database", ""))
        sql = str(payload.get("sql", "")).strip()
        if not re.match(r"^[a-zA-Z0-9_.-]{1,128}$", database):
            raise ValueError(f"Invalid database name: {database}")
        if not re.match(r"^CREATE\s+(?:UNIQUE\s+)?INDEX\b", sql, re.IGNORECASE):
            raise ValueError("Only CREATE [UNIQUE] INDEX DDL is allowed")
        return _run_cmd(
            [_hestia_bin("v-apply-mysql-index"), user, database, sql],
            timeout=120,
            dry_run=dry_run,
        )

    if action_type == "cgroup_set":
        user = _validate_user(str(payload.get("user", "")))
        domain = _validate_domain(str(payload.get("domain", "")))
        mem_high = str(payload.get("mem_high", "512M"))
        mem_max = str(payload.get("mem_max", "768M"))
        cpu_quota = str(payload.get("cpu_quota", "100%"))
        for v in (mem_high, mem_max):
            if not re.match(r"^[0-9]+[KMG]?$", v):
                raise ValueError(f"Invalid memory spec: {v}")
        if not re.match(r"^[0-9]+%$", cpu_quota):
            raise ValueError(f"Invalid CPU quota: {cpu_quota}")
        return _run_cmd(
            [_hestia_bin("v-change-web-domain-cgroup"), user, domain, mem_high, mem_max, cpu_quota],
            timeout=30,
            dry_run=dry_run,
        )

    if action_type == "service_restart":
        service = str(payload.get("service", ""))
        if not SERVICE_RE.match(service):
            raise ValueError(f"Invalid service name: {service}")
        return _run_cmd(
            [_hestia_bin("v-restart-service"), service, "no"],
            timeout=45,
            dry_run=dry_run,
        )

    if action_type == "docker_restart":
        app_name = str(payload.get("app", ""))
        if not re.match(r"^[a-zA-Z0-9._-]{1,96}$", app_name):
            raise ValueError(f"Invalid docker app: {app_name}")
        return _run_cmd(
            [_hestia_bin("v-restart-docker-app"), app_name],
            timeout=60,
            dry_run=dry_run,
        )

    if action_type == "ddos_mode":
        mode = str(payload.get("mode", "status")).lower()
        if mode == "on":
            args = [_hestia_bin("v-ddos-guard"), "--force-on"]
            if payload.get("zone"):
                args.extend(["--zone", str(payload["zone"])])
            return _run_cmd(args, timeout=30, dry_run=dry_run)
        if mode == "off":
            return _run_cmd([_hestia_bin("v-ddos-guard"), "--force-off"], timeout=30, dry_run=dry_run)
        return _run_cmd([_hestia_bin("v-ddos-guard"), "--run"], timeout=30, dry_run=dry_run)

    if action_type == "aide_rebaseline":
        return _run_cmd([_hestia_bin("v-add-sys-aide"), "reinit"], timeout=300, dry_run=dry_run)

    if action_type == "security_patch":
        return _run_cmd(
            [_hestia_bin("v-run-sys-maintenance"), "--security-updates", "--skip-cache-purge", "json"],
            timeout=600,
            dry_run=dry_run,
        )

    if action_type == "config_fix":
        user = _validate_user(str(payload.get("user", "")))
        domain = _validate_domain(str(payload.get("domain", "")))
        return _run_cmd(
            [_hestia_bin("v-scan-web-domain-config"), user, domain, "fix"],
            timeout=30,
            dry_run=dry_run,
        )

    raise ValueError(f"Unsupported catalog action_type: {action_type}")


def dispatch_action(
    module: str,
    action_type: str,
    target: str,
    title: str,
    summary: str,
    payload: Dict[str, Any],
    rollback_spec: Optional[Dict[str, Any]] = None,
    severity: str = "warning",
    reason: str = "",
    dry_run: bool = False,
    breaker_key: Optional[str] = None,
) -> Dict[str, Any]:
    """Route an autonomous action through policy mode, circuit breaker, approval queue, or executor."""
    pol = load_policy()
    mode = get_module_mode(module, pol)
    if mode == "off":
        return {"disposition": "skipped", "reason": "module_off"}

    safety = pol.get("safety", {})
    max_restarts = int(safety.get("circuit_breaker_max_restarts", 3))
    window_sec = int(safety.get("circuit_breaker_window_sec", 1800))

    if breaker_key:
        brk = check_circuit_breaker(breaker_key, max_count=max_restarts, window_sec=window_sec)
        if brk["open"]:
            return {
                "disposition": "blocked_by_circuit_breaker",
                "breaker": brk,
                "reason": f"Circuit breaker open for {breaker_key} ({brk['count']}/{max_restarts})",
            }

    if mode == "observe":
        act = record_action(
            module=module,
            action_type=action_type,
            target=target,
            summary=f"[OBSERVE] {summary}",
            status="observed",
            severity=severity,
            actor="autopilot",
            payload=payload,
            rollback_spec=None,
            output=reason,
        )
        return {"disposition": "observed", "action": act}

    if mode == "approve":
        apr = enqueue_approval(
            module=module,
            action_type=action_type,
            target=target,
            title=title,
            summary=summary,
            severity=severity,
            payload=payload,
            rollback_spec=rollback_spec,
            reason=reason,
        )
        return {"disposition": "queued_for_approval", "approval": apr}

    # mode == "auto"
    if breaker_key and not dry_run:
        record_breaker_event(breaker_key, max_count=max_restarts, window_sec=window_sec)

    rc, out = execute_catalog_action(action_type, payload, dry_run=dry_run)
    status = "dry_run" if dry_run else ("applied" if rc == 0 else "failed")
    act = record_action(
        module=module,
        action_type=action_type,
        target=target,
        summary=summary,
        status=status,
        severity=severity,
        actor="autopilot",
        payload=payload,
        rollback_spec=rollback_spec if status == "applied" else None,
        output=out,
    )
    if status in ("applied", "failed") and action_type != "firewall_ban":
        notify_unified(
            level="high" if status == "failed" else severity,
            title=f"[Autopilot:{module}] {title}",
            message=f"{summary}\nTarget: {target}\nStatus: {status}\n{out[:300]}",
            event_tag=f"autopilot_{module}",
            dry_run=dry_run,
        )
    return {"disposition": status, "rc": rc, "output": out, "action": act}


def approve_queued_action(approval_id: str, actor: str = "admin", dry_run: bool = False) -> Dict[str, Any]:
    apr = get_approval(approval_id)
    if not apr:
        raise ValueError(f"Approval not found: {approval_id}")
    if apr.get("status") != "pending":
        raise ValueError(f"Approval {approval_id} already decided ({apr.get('status')})")

    rc, out = execute_catalog_action(apr["action_type"], apr.get("payload", {}), dry_run=dry_run)
    status = "approved" if rc == 0 else "failed"
    updated = update_approval(
        approval_id,
        status=status,
        actor=actor,
        result={"rc": rc, "output": out[:1000]},
    )
    act = record_action(
        module=apr["module"],
        action_type=apr["action_type"],
        target=apr["target"],
        summary=f"[APPROVED by {actor}] {apr['summary']}",
        status="applied" if rc == 0 else "failed",
        severity=apr.get("severity", "info"),
        actor=actor,
        payload=apr.get("payload", {}),
        rollback_spec=apr.get("rollback_spec") if rc == 0 else None,
        output=out,
    )
    return {"approval": updated, "action": act, "rc": rc, "output": out}


def reject_queued_action(approval_id: str, actor: str = "admin", reason: str = "") -> Dict[str, Any]:
    apr = get_approval(approval_id)
    if not apr:
        raise ValueError(f"Approval not found: {approval_id}")
    if apr.get("status") != "pending":
        raise ValueError(f"Approval {approval_id} already decided ({apr.get('status')})")
    updated = update_approval(
        approval_id,
        status="rejected",
        actor=actor,
        result={"reason": reason or "Rejected by administrator"},
    )
    return {"approval": updated}


def rollback_recorded_action(action_id: str, actor: str = "admin", dry_run: bool = False) -> Dict[str, Any]:
    act = get_action(action_id)
    if not act:
        raise ValueError(f"Action not found: {action_id}")
    spec = act.get("rollback_spec")
    if not spec or not act.get("rollback_available"):
        raise ValueError(f"Action {action_id} has no available rollback")

    rb_type = str(spec.get("action_type", ""))
    rb_payload = dict(spec.get("payload", {}))
    rc, out = execute_catalog_action(rb_type, rb_payload, dry_run=dry_run)
    if rc == 0 and not dry_run:
        mark_action_rolled_back(action_id, actor=actor, output=out)
        record_action(
            module=act.get("module", "autopilot"),
            action_type=f"rollback:{rb_type}",
            target=act.get("target", "system"),
            summary=f"[ROLLBACK of {action_id}] {act.get('summary', '')}",
            status="applied",
            severity="info",
            actor=actor,
            payload=rb_payload,
            rollback_spec=None,
            output=out,
        )
    return {"rc": rc, "output": out, "action_id": action_id}
