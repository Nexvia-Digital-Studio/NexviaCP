"""Cross-module correlation engine, live telemetry aggregation, and transparent Health/Shield scoring."""

from __future__ import annotations

import ipaddress
import re
import subprocess
import time
from collections import Counter
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Dict, List, Optional, Set

from .ban_log import recently_banned_ips
from .executor import dispatch_action, notify_unified
from .policy import MODULE_META, get_hestia_dir, get_module_mode, load_policy, read_json
from .store import (
    clear_attack_lock,
    get_active_attack_locks,
    list_actions,
    list_approvals,
    list_circuit_breakers,
    list_incidents,
    resolve_incident,
    set_attack_lock,
    upsert_incident,
)
from .telemetry import (
    read_host_memory_mb,
    read_linux_psi,
    read_loadavg,
    read_recent_log_events,
    summarize_domain_events,
)


TRUSTED_PROXY_CONF = Path("/etc/nginx/conf.d/cloudflare.inc")


def _load_whitelist_ips() -> Set[str]:
    """Load global whitelisted IPs/CIDRs so auto-ban NEVER locks out admins."""
    wl: Set[str] = {"127.0.0.1", "::1"}
    hestia = get_hestia_dir()
    for candidate in (
        hestia / "data" / "security" / "global_whitelist.conf",
        hestia / "data" / "security" / "global_whitelist.txt",
        Path("/etc/hestiacp/global_whitelist.txt"),
    ):
        try:
            if candidate.exists():
                for line in candidate.read_text(encoding="utf-8").splitlines():
                    ip = line.strip().split("#", 1)[0].strip()
                    if ip:
                        wl.add(ip)
        except OSError:
            pass
    # Banning a proxy edge or the server itself would take down every site behind it.
    try:
        wl.update(entry.name for entry in (hestia / "data" / "ips").iterdir())
    except OSError:
        pass
    try:
        wl.update(re.findall(r"^\s*set_real_ip_from\s+([0-9a-fA-F:./]+);", TRUSTED_PROXY_CONF.read_text(encoding="utf-8"), re.M))
    except OSError:
        pass
    return wl


_PROTECTED_LOCAL_NETS = (
    ipaddress.ip_network("127.0.0.0/8"),
    ipaddress.ip_network("10.0.0.0/8"),
    ipaddress.ip_network("172.16.0.0/12"),
    ipaddress.ip_network("192.168.0.0/16"),
    ipaddress.ip_network("169.254.0.0/16"),
    ipaddress.ip_network("::1/128"),
    ipaddress.ip_network("fc00::/7"),
    ipaddress.ip_network("fe80::/10"),
)


def _is_whitelisted(ip_str: str, whitelist: Set[str]) -> bool:
    if ip_str in whitelist:
        return True
    try:
        addr = ipaddress.ip_address(ip_str)
        if addr.is_loopback or any(addr in net for net in _PROTECTED_LOCAL_NETS):
            return True
        for entry in whitelist:
            if "/" in entry:
                try:
                    if addr in ipaddress.ip_network(entry, strict=False):
                        return True
                except ValueError:
                    continue
    except ValueError:
        return True
    return False


def _read_ddos_state() -> Dict[str, Any]:
    data = read_json(Path("/var/lib/hestia/governance/ddos-guard.json"), {})
    if not data:
        return {
            "status": "idle",
            "mode": "NORMAL",
            "score": 0,
            "zones_protected": 0,
            "active_attack": False,
            "updated_at": None,
        }
    mode = str(data.get("mode", data.get("state", "NORMAL"))).upper()
    return {
        "status": "attack" if mode in ("ATTACK", "UNDER_ATTACK", "FORCED_ON") else "normal",
        "mode": mode,
        "score": float(data.get("score", data.get("last_score", 0)) or 0),
        "zones_protected": data.get("cloudflare_zones", len(data.get("prev_levels") or {})),
        "forced": data.get("forced"),
        "forced_until": int(data.get("forced_at", 0) or 0) + 21600 if data.get("forced") else None,
        "outcome": data.get("outcome"),
        "failed_zones": data.get("failed_zones", 0),
        "local_protection": bool(data.get("local_ip")),
        "active_attack": mode in ("ATTACK", "UNDER_ATTACK", "FORCED_ON"),
        "signals": data.get("signals", data.get("metrics", {})),
        "updated_at": data.get("updated") or data.get("updated_at") or data.get("last_run"),
        "raw": data,
    }


def _event_age(event: Dict[str, Any], now_ts: float) -> Optional[float]:
    """Seconds since a healing event, None when its time cannot be read."""
    value = event.get("timestamp") or event.get("time")
    try:
        if isinstance(value, str):
            value = datetime.fromisoformat(value.replace("Z", "+00:00")).timestamp()
        return now_ts - float(value)
    except (TypeError, ValueError):
        return None


def _read_healing_state() -> Dict[str, Any]:
    base = Path("/var/lib/hestia/healing")
    summary = read_json(base / "summary.json", {})
    events = read_json(base / "events.json", [])
    if not isinstance(events, list):
        events = []
    now_ts = time.time()
    ages = [_event_age(ev, now_ts) for ev in events]
    recent_24h = sum(age is not None and age <= 86400 for age in ages)
    return {
        "summary": summary,
        "events_count": len(events),
        "heals_24h": recent_24h,
        "recent_events": events[:20],
    }


def _read_aide_state() -> Dict[str, Any]:
    hestia = get_hestia_dir()
    report = read_json(hestia / "data" / "aide" / "last-check.json", {})
    installed = Path("/etc/cron.d/nexvia-aide").exists() or bool(report)
    db_ready = Path("/var/lib/aide/nexvia.db").exists()
    initializing = False
    try:
        chk = subprocess.run(["pgrep", "-x", "aide"], capture_output=True, timeout=2, check=False)
        initializing = chk.returncode == 0
    except Exception:
        pass

    if not installed:
        status = "unconfigured"
    elif initializing:
        status = "initializing"
    elif report and report.get("status"):
        status = str(report["status"])
    elif db_ready:
        status = "baseline_ready"
    else:
        status = "pending_init"

    return {
        "installed": installed,
        "initializing": initializing,
        "db_ready": db_ready,
        "status": status,
        "added": int(report.get("added", 0) or 0),
        "removed": int(report.get("removed", 0) or 0),
        "changed": int(report.get("changed", 0) or 0),
        "checked_at": report.get("checked_at") or report.get("timestamp") or report.get("date"),
        "raw": report,
    }


def _read_cve_state() -> Dict[str, Any]:
    hestia = get_hestia_dir()
    report = read_json(hestia / "data" / "cves" / "last-report.json", {})
    sec_updates = report.get("security_updates", report.get("security_count", 0))
    php_audit = report.get("php_security") or {}
    runtimes = php_audit.get("runtimes", [])
    legacy = php_audit.get("binaries", [])
    return {
        "security_updates_count": len(sec_updates) if isinstance(sec_updates, list) else int(sec_updates or 0),
        "php_vulnerable_count": sum(not item.get("patched") for item in runtimes)
            if runtimes else sum(str(item.get("status")).lower() == "vulnerable" for item in legacy),
        "php_audit_known": bool(runtimes or legacy),
        "checked_at": report.get("generated_at") or report.get("timestamp"),
        "raw": report,
    }


def _read_anomalies_state() -> Dict[str, Any]:
    hestia = get_hestia_dir()
    anom_root = hestia / "data" / "anomalies"
    active: List[Dict[str, Any]] = []
    if anom_root.exists():
        for alerts_file in anom_root.glob("*/alerts.json"):
            domain = alerts_file.parent.name
            rows = read_json(alerts_file, [])
            if not isinstance(rows, list):
                continue
            for r in rows:
                if not r.get("resolved") and not r.get("acknowledged"):
                    item = dict(r)
                    item.setdefault("domain", domain)
                    active.append(item)
    active.sort(key=lambda x: str(x.get("timestamp", "")), reverse=True)
    return {
        "active_count": len(active),
        "critical_count": sum(1 for a in active if str(a.get("severity", "")).lower() == "critical"),
        "active": active[:30],
    }


def _memory_mb(value: Any) -> int:
    """systemd size ("512M", "2G") -> MB; "unlimited" reserves nothing countable."""
    match = re.fullmatch(r"(\d+)([MG])", str(value or ""))
    return int(match[1]) * (1024 if match[2] == "G" else 1) if match else 0


def _read_governance_state() -> Dict[str, Any]:
    """State files of nexvia-demand-engine.py (upper-case keys)."""
    gov_dir = Path("/var/lib/hestia/governance")
    domains: List[Dict[str, Any]] = []
    total_allocated_mb = 0
    boosted_count = 0
    if gov_dir.exists():
        for jf in sorted(gov_dir.glob("*.json")):
            if jf.name in ("ddos-guard.json", "docker-stats.snapshot.json"):
                continue
            row = read_json(jf, {})
            if not isinstance(row, dict) or "DOMAIN" not in row:
                continue
            domains.append(row)
            total_allocated_mb += _memory_mb(row.get("MEMORY_MAX"))
            if str(row.get("STATUS", "")).lower() == "boosted":
                boosted_count += 1
    return {
        "domains_count": len(domains),
        "boosted_count": boosted_count,
        "total_allocated_mb": total_allocated_mb,
        "domains": domains,
    }


def _read_certs_state() -> Dict[str, Any]:
    hestia = get_hestia_dir()
    report = read_json(hestia / "data" / "health" / "certs-report.json", {})
    certs = report.get("certs", report.get("certificates", []))
    dates = [c["days_left"] for c in certs if isinstance(c.get("days_left"), (int, float))]
    return {
        "total": len(certs),
        "expiring_14d": sum(days <= 14 for days in dates),
        "expired": sum(days < 0 for days in dates),
        "checked_at": report.get("generated") or report.get("generated_at"),
    }


def _read_malware_state() -> Dict[str, Any]:
    hestia = get_hestia_dir()
    users_dir = hestia / "data" / "users"
    total_threats = 0
    infected_domains: List[Dict[str, Any]] = []
    if users_dir.exists():
        for mf in users_dir.glob("*/malware/*.json"):
            rep = read_json(mf, {})
            if not isinstance(rep, dict):
                continue
            findings = rep.get("findings", [])
            if isinstance(findings, list) and len(findings) > 0:
                total_threats += len(findings)
                infected_domains.append({
                    "user": mf.parent.parent.name,
                    "domain": mf.stem,
                    "threats": len(findings),
                    "scanned_at": rep.get("scan_time"),
                })
    return {
        "total_threats": total_threats,
        "infected_domains": infected_domains,
    }


def compute_scores(
    host_mem: Dict[str, int],
    psi_cpu: float,
    psi_mem: float,
    ddos: Dict[str, Any],
    healing: Dict[str, Any],
    anomalies: Dict[str, Any],
    aide: Dict[str, Any],
    cves: Dict[str, Any],
    malware: Dict[str, Any],
    certs: Dict[str, Any],
    breakers: List[Dict[str, Any]],
) -> Dict[str, Any]:
    """Compute transparent 0-100 System Health and Security Shield scores with explicit reasons."""
    health = 100
    health_reasons: List[Dict[str, Any]] = []

    if host_mem.get("used_pct", 0) >= 92:
        health -= 25
        health_reasons.append({"penalty": -25, "source": "resources", "reason": f"Host RAM critical ({host_mem['used_pct']}%)"})
    elif host_mem.get("used_pct", 0) >= 85:
        health -= 12
        health_reasons.append({"penalty": -12, "source": "resources", "reason": f"Host RAM high ({host_mem['used_pct']}%)"})

    if psi_cpu >= 25.0:
        health -= 15
        health_reasons.append({"penalty": -15, "source": "resources", "reason": f"High CPU pressure (PSI {psi_cpu:.1f}%)"})
    if psi_mem >= 15.0:
        health -= 15
        health_reasons.append({"penalty": -15, "source": "resources", "reason": f"High memory pressure (PSI {psi_mem:.1f}%)"})

    open_breakers = [b for b in breakers if b.get("open")]
    if open_breakers:
        pen = min(30, len(open_breakers) * 15)
        health -= pen
        health_reasons.append({"penalty": -pen, "source": "healing", "reason": f"{len(open_breakers)} open circuit breaker(s)"})

    if anomalies["critical_count"] > 0:
        pen = min(20, anomalies["critical_count"] * 8)
        health -= pen
        health_reasons.append({"penalty": -pen, "source": "anomalies", "reason": f"{anomalies['critical_count']} critical domain anomaly(ies)"})

    if certs["expired"] > 0:
        pen = min(20, certs["expired"] * 10)
        health -= pen
        health_reasons.append({"penalty": -pen, "source": "health", "reason": f"{certs['expired']} expired SSL certificate(s)"})
    elif certs["expiring_14d"] > 0:
        health -= 5
        health_reasons.append({"penalty": -5, "source": "health", "reason": f"{certs['expiring_14d']} SSL certificate(s) expiring within 14d"})

    shield = 100
    shield_reasons: List[Dict[str, Any]] = []

    if ddos.get("active_attack"):
        shield -= 30
        shield_reasons.append({"penalty": -30, "source": "ddos", "reason": f"Active DDoS mitigation (score {ddos['score']:.0f})"})
    elif float(ddos.get("score", 0)) >= 35:
        shield -= 10
        shield_reasons.append({"penalty": -10, "source": "ddos", "reason": f"Elevated traffic pressure (DDoS score {ddos['score']:.0f})"})

    if malware["total_threats"] > 0:
        pen = min(35, 15 + malware["total_threats"] * 5)
        shield -= pen
        shield_reasons.append({"penalty": -pen, "source": "malware", "reason": f"{malware['total_threats']} active malware finding(s)"})

    aide_changes = aide["added"] + aide["removed"] + aide["changed"]
    if aide_changes > 0:
        pen = min(20, 10 + aide_changes)
        shield -= pen
        shield_reasons.append({"penalty": -pen, "source": "aide", "reason": f"AIDE detected {aide_changes} system file change(s)"})

    if cves["php_vulnerable_count"] > 0:
        shield -= 20
        shield_reasons.append({"penalty": -20, "source": "cves", "reason": f"{cves['php_vulnerable_count']} vulnerable PHP runtime(s)"})
    if cves["security_updates_count"] > 0:
        pen = min(15, cves["security_updates_count"] * 3)
        shield -= pen
        shield_reasons.append({"penalty": -pen, "source": "cves", "reason": f"{cves['security_updates_count']} pending OS security update(s)"})

    return {
        "health_score": max(0, min(100, health)),
        "health_reasons": health_reasons,
        "shield_score": max(0, min(100, shield)),
        "shield_reasons": shield_reasons,
    }


def correlate_and_react(
    nginx_log_dir: Optional[Path] = None,
    dry_run: bool = False,
) -> Dict[str, Any]:
    """Run deterministic cross-module correlation rules and route resulting actions through policy."""
    pol = load_policy()
    safety = pol.get("safety", {})
    log_dir = nginx_log_dir or Path("/var/log/nginx/domains")
    ddos = _read_ddos_state()
    anomalies = _read_anomalies_state()
    healing = _read_healing_state()
    aide = _read_aide_state()
    cves = _read_cve_state()
    malware = _read_malware_state()
    gov = _read_governance_state()

    correlated_actions: List[Dict[str, Any]] = []
    new_incidents: List[Dict[str, Any]] = []

    # Rule 1: DDoS <-> Resource Governance attack lock
    attack_ttl = int(safety.get("ddos_attack_lock_ttl_sec", 900))
    ddos_pressure = bool(ddos.get("active_attack")) or int(ddos.get("signals", {}).get("syn_recv", 0)) >= 1000
    if ddos.get("active_attack") or ddos_pressure:
        set_attack_lock(
            "*",
            score=float(ddos.get("score", 55)),
            reason="Global DDoS Shield active — blocking RAM/CPU scale-up for attack traffic",
            ttl_sec=attack_ttl,
        )
        if ddos_pressure:
            signals = ddos.get("signals", {})
            most_active = ", ".join(f"{domain} ({count})" for domain, count in signals.get("top_domains", []))
            mitigation = (
                f"{ddos['zones_protected']} Cloudflare bölgesinde saldırı koruması etkin."
                if ddos.get("zones_protected") else
                ("Yerel güvenlik duvarı kuralı etkin." if ddos.get("local_protection")
                 else "Koruma uygulandığı henüz doğrulanmadı.")
            )
            inc = upsert_incident(
                correlation_key="ddos_global_attack",
                title="DDoS baskısı tespit edildi",
                summary=(
                    f"Trafik skoru {ddos.get('score', 0):.1f}/100 · Son dakika {signals.get('req_1m', 0)} istek.\n"
                    + (f"En yoğun alan adları: {most_active}.\n" if most_active else "")
                    + f"{mitigation} Otomatik kaynak artışı geçici olarak durduruldu."
                ),
                severity="critical",
                modules=["ddos", "resources", "waf"],
                target="global",
                evidence={"ddos_score": ddos.get("score", 0), "mode": ddos.get("mode"), "signals": signals,
                          "outcome": ddos.get("outcome"), "zones_protected": ddos.get("zones_protected", 0)},
                recommendation="Oto-Güvenlik kartında Cloudflare korumasının uygulanıp uygulanmadığını kontrol edin.",
            )
            new_incidents.append(inc)
    else:
        # Clear global lock if DDoS calm
        if "*" in get_active_attack_locks():
            clear_attack_lock("*")

    # Rule 2: Repeat WAF/403/429 offender detection across Nginx domain logs (TZ-aware!)
    waf_threshold = int(safety.get("waf_autoban_threshold", 15))
    waf_window = int(safety.get("waf_autoban_window_sec", 300))
    whitelist = _load_whitelist_ips()
    ip_offenses: Counter[str] = Counter()
    ip_domains: Dict[str, Set[str]] = {}

    if log_dir.exists():
        for lf in log_dir.glob("*.log"):
            if lf.name.endswith(".error.log") or lf.name.endswith(".bytes"):
                continue
            domain = lf.name[:-4]
            # The panel's own log format has no quotes around the request
            evs = read_recent_log_events(lf, window_sec=waf_window, include_native_request=True)
            if not evs:
                continue
            summary = summarize_domain_events(evs)
            for ip, cnt in summary["waf_offenders"]:
                if not _is_whitelisted(ip, whitelist):
                    ip_offenses[ip] += cnt
                    ip_domains.setdefault(ip, set()).add(domain)
            # Per-domain bot flood attack lock
            if summary["requests"] >= 120 and (
                summary["bot_requests"] / max(1, summary["requests"]) >= 0.75
                or (summary["err_403"] + summary["err_429"]) >= waf_threshold * 2
            ):
                set_attack_lock(
                    domain,
                    score=min(100.0, summary["requests"] / 5.0),
                    reason=f"Bot/WAF flood on {domain} ({summary['bot_requests']}/{summary['requests']} bot reqs)",
                    ttl_sec=attack_ttl,
                )

    for ip, cnt in ip_offenses.most_common(10):
        if cnt < waf_threshold:
            continue
        domains_hit = sorted(ip_domains.get(ip, set()))
        inc = upsert_incident(
            correlation_key=f"waf_offender:{ip}",
            title=f"Repeat WAF Offender Detected: {ip}",
            summary=f"IP {ip} triggered {cnt} HTTP 403/429 blocks in the last {waf_window}s across {', '.join(domains_hit[:3])}.",
            severity="high",
            modules=["waf", "ddos"],
            target=ip,
            evidence={"ip": ip, "blocks": cnt, "window_sec": waf_window, "domains": domains_hit},
            recommendation=f"Ban {ip} in firewall WEB chain.",
        )
        new_incidents.append(inc)
        res = dispatch_action(
            module="waf",
            action_type="firewall_ban",
            target=ip,
            title=f"Auto-Ban Repeat WAF Offender {ip}",
            summary=f"Ban {ip} (WEB chain) after {cnt} WAF/403/429 violations in {waf_window}s on {', '.join(domains_hit[:3])}.",
            payload={"ip": ip, "chain": "WEB"},
            rollback_spec={"action_type": "firewall_unban", "payload": {"ip": ip, "chain": "WEB"}},
            severity="high",
            reason=f"{cnt} blocks >= threshold {waf_threshold}",
            dry_run=dry_run,
            breaker_key=f"waf_ban:{ip}",
        )
        correlated_actions.append(res)

    # Rule 3: Healing OOM <-> Resource Governance correlation
    for ev in healing.get("recent_events", [])[:10]:
        age = _event_age(ev, time.time())
        if age is None or age > 1800:
            continue
        root_cause = str(ev.get("type", ""))
        service = str(ev.get("service", ""))
        if "OOM" in root_cause or "max_children" in str(ev.get("diagnosis", "")):
            inc = upsert_incident(
                correlation_key=f"oom_healing:{service}",
                title=f"Memory Pressure Triggered Healing on {service}",
                summary=f"Self-Healing observed {root_cause} on {service}. Correlated with Resource Governance to prevent blind restart loops.",
                severity="high",
                modules=["healing", "resources"],
                target=service,
                evidence={"event": ev},
                recommendation="Review domain RAM ceiling / PHP-FPM max_children or adjust host RAM budget.",
            )
            new_incidents.append(inc)

    # Rule 4: Anomaly <-> Slow Query / Error correlation
    for an in anomalies.get("active", [])[:10]:
        dom = str(an.get("domain", ""))
        metric = str(an.get("metric", ""))
        if metric in ("error_5xx", "error_rate", "requests") and str(an.get("severity", "")).lower() == "critical":
            dom_gov = next((d for d in gov.get("domains", []) if d.get("DOMAIN") == dom), None)
            evidence: Dict[str, Any] = {"anomaly": an}
            if dom_gov:
                evidence["resource_state"] = dom_gov.get("STATUS")
                evidence["distress_score"] = dom_gov.get("DEMAND_SCORE")
            inc = upsert_incident(
                correlation_key=f"anomaly_domain:{dom}:{metric}",
                title=f"Critical Domain Anomaly on {dom} ({metric})",
                summary=f"{dom} deviated sharply on {metric} (actual {an.get('actual')} vs baseline {an.get('expected')}).",
                severity="critical",
                modules=["anomalies", "resources"],
                target=dom,
                evidence=evidence,
                recommendation="Inspect domain error log, DB slow queries, and current resource state.",
            )
            new_incidents.append(inc)

    # Rule 5: High-risk combined security posture (Malware + AIDE or Malware + PHP CVE)
    aide_changes = aide["added"] + aide["removed"] + aide["changed"]
    if malware["total_threats"] > 0 and (aide_changes > 0 or cves["php_vulnerable_count"] > 0):
        inc = upsert_incident(
            correlation_key="security_posture_compound",
            title="Compound Security Risk: Active Malware + Integrity/CVE Alert",
            summary=f"{malware['total_threats']} malware finding(s) alongside {aide_changes} AIDE file change(s) and {cves['php_vulnerable_count']} vulnerable PHP runtime(s).",
            severity="critical",
            modules=["malware", "maintenance"],
            target="system",
            evidence={
                "malware": malware["infected_domains"],
                "aide_changes": aide_changes,
                "php_vulnerable": cves["php_vulnerable_count"],
            },
            recommendation="Quarantine infected files, audit AIDE diff, and apply pending security patches immediately.",
        )
        new_incidents.append(inc)

    now = time.time()
    burst_count = len(recently_banned_ips(get_hestia_dir() / "log", now - 300, now))
    if burst_count >= 20:
        new_incidents.append(upsert_incident(
            correlation_key="firewall_ban_burst",
            title="Güvenlik duvarında ani engelleme artışı",
            summary=f"Son 5 dakikada {burst_count} farklı IP engellendi.",
            severity="critical", modules=["waf"], target="global",
            recommendation="Otopilot İstatistik ve Analitik ekranında trafiği inceleyin.",
        ))
    if malware["total_threats"]:
        new_incidents.append(upsert_incident(
            correlation_key="malware_detected",
            title="Zararlı yazılım taramasında bulgu tespit edildi",
            summary=f"{len(malware['infected_domains'])} sitede {malware['total_threats']} bulgu var.",
            severity="critical", modules=["malware"], target="global",
            recommendation="Oto-Güvenlik ekranında site taramalarını inceleyin.",
        ))

    immediate_keys = {"ddos_global_attack", "firewall_ban_burst", "malware_detected"}
    present_keys = {inc["correlation_key"] for inc in new_incidents}
    if not dry_run:
        for inc in list_incidents(active_only=True):
            key = inc["correlation_key"]
            if key in present_keys:
                continue
            last_seen = datetime.fromisoformat(inc["updated_at"]).timestamp()
            if key.startswith("anomaly_domain:"):
                resolve_incident(inc["id"], actor="autopilot")
            elif key.startswith(("waf_offender:", "oom_healing:")) and now - last_seen >= 1800:
                resolve_incident(inc["id"], actor="autopilot")
            elif key in immediate_keys and (key == "malware_detected" or now - last_seen >= 900):
                resolve_incident(inc["id"], actor="autopilot")

    if new_incidents:
        for inc in new_incidents:
            if inc["correlation_key"] in immediate_keys and int(inc.get("occurrences", 1)) == 1:
                notify_unified(
                    level=str(inc.get("severity", "warning")),
                    title=f"[Nexvia Autopilot] {inc.get('title', 'Incident')}",
                    message=f"{inc.get('summary', '')}\nHedef: {inc.get('target', 'system')}\nÖneri: {inc.get('recommendation', '')}",
                    event_tag="autopilot_incident",
                    extra={"service": ",".join(inc.get("modules", [])), "domain": inc.get("target", "system"), "status": "INCIDENT_OPEN"},
                    dry_run=dry_run,
                )

    return {
        "correlated_actions": correlated_actions,
        "incidents_updated": len(new_incidents),
        "attack_locks": get_active_attack_locks(),
    }


def build_unified_status() -> Dict[str, Any]:
    """Assemble the complete live snapshot for the Nexvia Autopilot Control Center."""
    pol = load_policy()
    safety = pol.get("safety", {})
    host_mem = read_host_memory_mb()
    psi_cpu = read_linux_psi("cpu", "avg60")
    psi_mem = read_linux_psi("memory", "avg60")
    load1, load5, load15 = read_loadavg()

    ddos = _read_ddos_state()
    healing = _read_healing_state()
    aide = _read_aide_state()
    cves = _read_cve_state()
    anomalies = _read_anomalies_state()
    gov = _read_governance_state()
    certs = _read_certs_state()
    malware = _read_malware_state()
    breakers = list_circuit_breakers(
        window_sec=int(safety.get("circuit_breaker_window_sec", 1800)),
        max_count=int(safety.get("circuit_breaker_max_restarts", 3)),
    )
    scores = compute_scores(
        host_mem, psi_cpu, psi_mem, ddos, healing, anomalies, aide, cves, malware, certs, breakers
    )

    approvals_pending = list_approvals(status="pending")
    actions_recent = list_actions(limit=60)
    incidents_active = list_incidents(active_only=True)
    attack_locks = get_active_attack_locks()

    budget_pct = int(safety.get("host_ram_budget_pct", 85))
    host_total_mb = host_mem.get("total_mb", 0)
    ram_budget_mb = int(host_total_mb * (budget_pct / 100.0)) if host_total_mb else 0

    modules_summary: Dict[str, Any] = {}
    for mod_key, meta in MODULE_META.items():
        modules_summary[mod_key] = {
            "key": mod_key,
            "name_en": meta["name_en"],
            "name_tr": meta["name_tr"],
            "category": meta["category"],
            "mode": get_module_mode(mod_key, pol),
        }

    return {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "policy": pol,
        "modules": modules_summary,
        "scores": scores,
        "host": {
            "memory": host_mem,
            "ram_budget_pct": budget_pct,
            "ram_budget_mb": ram_budget_mb,
            "allocated_mb": gov["total_allocated_mb"],
            "psi_cpu_avg60": round(psi_cpu, 2),
            "psi_mem_avg60": round(psi_mem, 2),
            "loadavg": [round(load1, 2), round(load5, 2), round(load15, 2)],
        },
        "subsystems": {
            "ddos": ddos,
            "healing": healing,
            "aide": aide,
            "cves": cves,
            "anomalies": anomalies,
            "resources": {
                "domains_count": gov["domains_count"],
                "boosted_count": gov["boosted_count"],
                "total_allocated_mb": gov["total_allocated_mb"],
            },
            "certs": certs,
            "malware": malware,
        },
        "counts": {
            "pending_approvals": len(approvals_pending),
            "active_incidents": len(incidents_active),
            "open_breakers": sum(1 for b in breakers if b.get("open")),
            "attack_locks": len(attack_locks),
            "rollbackable_actions": sum(1 for a in actions_recent if a.get("rollback_available")),
        },
        "approvals": approvals_pending,
        "incidents": incidents_active,
        "actions": actions_recent,
        "circuit_breakers": breakers,
        "attack_locks": attack_locks,
    }
