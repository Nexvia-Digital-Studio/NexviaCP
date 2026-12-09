"""Statistical analytics & per-domain / global telemetry aggregation for Nexvia Autopilot."""

from __future__ import annotations

import ipaddress
import json
import os
import re
import subprocess
import time
from collections import Counter
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple
from zoneinfo import ZoneInfo

from .policy import get_hestia_dir, read_json
from .store import get_active_attack_locks, list_actions, list_incidents
from .telemetry import read_recent_log_events

PERIOD_SECONDS = {
    "1h": 3600,
    "24h": 86400,
    "7d": 7 * 86400,
    "30d": 30 * 86400,
}

CHART_TIMEZONE = ZoneInfo("Europe/Istanbul")

DOMAIN_SAFE_RE = re.compile(r"^[a-zA-Z0-9][a-zA-Z0-9._-]{0,252}$")


def _fmt_label(ts: float, period: str) -> str:
    dt = datetime.fromtimestamp(ts, CHART_TIMEZONE)
    if period in ("1h", "24h"):
        return dt.strftime("%H:%M")
    return dt.strftime("%d %b %H:00")


def _downsample(points: List[Dict[str, Any]], max_points: int = 48) -> List[Dict[str, Any]]:
    if len(points) <= max_points:
        return points
    step = len(points) / float(max_points)
    out: List[Dict[str, Any]] = []
    idx = 0.0
    while int(idx) < len(points) and len(out) < max_points:
        out.append(points[int(idx)])
        idx += step
    if points and out[-1] is not points[-1]:
        out[-1] = points[-1]
    return out


def _read_jsonl(path: Path, cutoff_ts: float, ts_key: str = "ts") -> List[Dict[str, Any]]:
    rows: List[Dict[str, Any]] = []
    if not path.exists():
        return rows
    try:
        with path.open("r", encoding="utf-8", errors="ignore") as fh:
            for line in fh:
                line = line.strip()
                if not line:
                    continue
                try:
                    doc = json.loads(line)
                    t = float(doc.get(ts_key, 0) or 0)
                    if t >= cutoff_ts:
                        rows.append(doc)
                except Exception:
                    continue
    except OSError:
        pass
    return rows


def _discover_domains(gov_dir: Path, anom_dir: Path, nginx_log_dir: Path) -> Tuple[List[str], Dict[str, Dict[str, Any]]]:
    gov_by_domain: Dict[str, Dict[str, Any]] = {}
    domains_set = set()

    if gov_dir.exists():
        for jf in sorted(gov_dir.glob("*.json")):
            if jf.name in ("ddos-guard.json", "docker-stats.snapshot.json"):
                continue
            doc = read_json(jf, {})
            d = doc.get("DOMAIN") or doc.get("domain")
            if d and DOMAIN_SAFE_RE.match(str(d)):
                domains_set.add(str(d))
                gov_by_domain[str(d)] = doc

    if anom_dir.exists():
        for sub in anom_dir.iterdir():
            if sub.is_dir() and DOMAIN_SAFE_RE.match(sub.name):
                domains_set.add(sub.name)

    if nginx_log_dir.exists():
        for lf in nginx_log_dir.glob("*.log"):
            if lf.name.endswith(".error.log") or lf.name.endswith(".bytes"):
                continue
            d = lf.name[:-4]
            if DOMAIN_SAFE_RE.match(d):
                domains_set.add(d)

    return sorted(domains_set), gov_by_domain


def _parse_iso_ts(val: Any) -> float:
    if isinstance(val, (int, float)):
        return float(val)
    if isinstance(val, str) and val:
        try:
            return datetime.fromisoformat(val.replace("Z", "+00:00")).timestamp()
        except Exception:
            pass
    return 0.0


def _active_web_bans() -> list[ipaddress.IPv4Network] | None:
    try:
        rules = subprocess.run(
            ["/sbin/iptables", "-w", "2", "-S"], capture_output=True, text=True, timeout=4, check=True
        ).stdout.splitlines()
    except (OSError, subprocess.SubprocessError):
        return None
    if not any(line.startswith("-A INPUT ") and line.endswith(" -j fail2ban-WEB") for line in rules):
        return []
    return [
        ipaddress.IPv4Network(match.group(1))
        for line in rules
        if (match := re.fullmatch(r"-A fail2ban-WEB -s ([0-9./]+) -j DROP", line))
    ]


def _web_ban_status(ip: str, bans: list[ipaddress.IPv4Network] | None) -> str:
    try:
        address = ipaddress.IPv4Address(ip)
    except ValueError:
        return "unsupported"
    if bans is None:
        return "unavailable"
    if any(net.prefixlen == 32 and address in net for net in bans):
        return "active"
    if any(address in net for net in bans):
        return "range"
    return "clear"


def build_analytics(
    domain: str = "all",
    period: str = "24h",
    gov_dir: Optional[Path] = None,
    nginx_log_dir: Optional[Path] = None,
    anom_dir: Optional[Path] = None,
) -> Dict[str, Any]:
    """Build complete statistical analytics snapshot (global or filtered per-domain)."""
    period = period if period in PERIOD_SECONDS else "24h"
    window_sec = PERIOD_SECONDS[period]
    now = time.time()
    cutoff = now - window_sec

    hestia = get_hestia_dir()
    g_dir = gov_dir or Path("/var/lib/hestia/governance")
    n_dir = nginx_log_dir or Path("/var/log/nginx/domains")
    a_dir = anom_dir or (hestia / "data" / "anomalies")

    target = domain.strip() if domain and domain != "all" else "all"
    if target != "all" and not DOMAIN_SAFE_RE.match(target):
        target = "all"

    all_domains, gov_map = _discover_domains(g_dir, a_dir, n_dir)
    attack_locks = get_active_attack_locks()

    # 1. DDoS History (global attack score & traffic waves)
    ddos_rows = _read_jsonl(g_dir / "ddos-history.jsonl", cutoff, ts_key="ts")
    ddos_series: List[Dict[str, Any]] = []
    peak_ddos_score = 0.0
    attack_ticks = 0
    for r in ddos_rows:
        sc = float(r.get("score", 0) or 0)
        if sc > peak_ddos_score:
            peak_ddos_score = sc
        if sc >= 55.0:
            attack_ticks += 1
        ddos_series.append({
            "ts": int(r.get("ts", 0)),
            "label": _fmt_label(float(r.get("ts", 0)), period),
            "score": round(sc, 1),
            "req": int(r.get("req", 0) or 0),
            "err_rate": round(float(r.get("err_rate", 0) or 0) * 100.0, 1),
            "load1": round(float(r.get("load1", 0) or 0), 2),
            "syn_recv": int(r.get("syn_recv", 0) or 0),
        })
    ddos_series = _downsample(ddos_series, max_points=48)

    # 2. Recent Nginx log inspection for IP, Path/URI, Bot & Status Code analytics
    # Cap live log inspection window to <= 24h tail (2MB per domain) so response stays <200ms
    log_window = min(window_sec, 86400)
    domains_to_scan = [target] if target != "all" else all_domains

    status_buckets = Counter({"2xx": 0, "3xx": 0, "403": 0, "404": 0, "4xx_other": 0, "5xx": 0})
    ip_total: Counter[str] = Counter()
    ip_blocked: Counter[str] = Counter()
    ip_5xx: Counter[str] = Counter()
    ip_bot: Counter[str] = Counter()
    ip_domains: Dict[str, set] = {}
    path_hits: Counter[str] = Counter()
    path_errors: Counter[str] = Counter()
    domain_log_stats: Dict[str, Dict[str, Any]] = {}

    total_reqs = 0
    total_bots = 0
    total_4xx = 0
    total_5xx = 0
    all_rts: List[float] = []

    for dom in domains_to_scan:
        lf = n_dir / f"{dom}.log"
        # Smaller tail budget when scanning all domains to keep page ultra-fast
        tail_cap = 2 * 1024 * 1024 if target != "all" else 512 * 1024
        evs = read_recent_log_events(
            lf, window_sec=log_window, now_utc=now, max_tail_bytes=tail_cap,
            include_native_request=True,
        )
        d_req = 0
        d_bot = 0
        d_4xx = 0
        d_5xx = 0
        d_403 = 0
        d_ips = set()
        d_rts: List[float] = []

        for ev in evs:
            d_req += 1
            total_reqs += 1
            d_ips.add(ev.ip)
            ip_total[ev.ip] += 1
            ip_domains.setdefault(ev.ip, set()).add(dom)
            if ev.is_bot:
                d_bot += 1
                total_bots += 1
                ip_bot[ev.ip] += 1

            clean_path = ev.uri.split("?", 1)[0][:120] or "/"
            path_key = clean_path if target != "all" else f"{dom}{clean_path}"
            path_hits[path_key] += 1

            if 200 <= ev.status < 300:
                status_buckets["2xx"] += 1
            elif 300 <= ev.status < 400:
                status_buckets["3xx"] += 1
            elif ev.status == 403:
                status_buckets["403"] += 1
                d_4xx += 1
                d_403 += 1
                total_4xx += 1
                ip_blocked[ev.ip] += 1
                path_errors[path_key] += 1
            elif ev.status == 404:
                status_buckets["404"] += 1
                d_4xx += 1
                total_4xx += 1
                path_errors[path_key] += 1
            elif 400 <= ev.status < 500:
                status_buckets["4xx_other"] += 1
                d_4xx += 1
                total_4xx += 1
                if ev.status == 429:
                    ip_blocked[ev.ip] += 1
                path_errors[path_key] += 1
            elif ev.status >= 500:
                status_buckets["5xx"] += 1
                d_5xx += 1
                total_5xx += 1
                ip_5xx[ev.ip] += 1
                path_errors[path_key] += 1

            if ev.response_time is not None:
                d_rts.append(ev.response_time)
                all_rts.append(ev.response_time)

        domain_log_stats[dom] = {
            "requests": d_req,
            "bot_requests": d_bot,
            "err_4xx": d_4xx,
            "err_403": d_403,
            "err_5xx": d_5xx,
            "unique_ips": len(d_ips),
            "avg_rt_ms": round((sum(d_rts) / len(d_rts)) * 1000.0, 1) if d_rts else 0.0,
        }

    # 3. Per-domain Demand History time-series (when a specific domain is selected)
    domain_series: List[Dict[str, Any]] = []
    domain_series_window = None
    if target != "all":
        hist_dir = g_dir / "history"
        if hist_dir.exists():
            matched_files = sorted(hist_dir.glob(f"*_{target}.jsonl"))
            if matched_files:
                hrows = _read_jsonl(matched_files[0], cutoff, ts_key="t")
                for hr in hrows:
                    domain_series_window = "10m"
                    domain_series.append({
                        "ts": int(hr.get("t", 0)),
                        "label": _fmt_label(float(hr.get("t", 0)), period),
                        "req": int(hr.get("req", 0) or 0),
                        "dyn": int(hr.get("dyn", 0) or 0),
                        "users": int(hr.get("usr", 0) or 0),
                        "rt_ms": round(float(hr.get("rt", 0) or 0) * 1000.0, 1),
                    })
        # Use hourly metrics when demand history has too few samples.
        if len(domain_series) < 3:
            mfile = a_dir / target / "metrics.json"
            mrows = read_json(mfile, [])
            if isinstance(mrows, list):
                hourly_series = []
                for mr in mrows:
                    ep = float(mr.get("epoch", 0) or 0)
                    if ep >= cutoff:
                        hourly_series.append({
                            "ts": int(ep),
                            "label": _fmt_label(ep, period),
                            "req": int(mr.get("requests", 0) or 0),
                            "dyn": int(mr.get("requests", 0) or 0),
                            "users": int(mr.get("unique_ips", 0) or 0),
                            "rt_ms": 0.0,
                            "err_rate": float(mr.get("error_rate", 0) or 0),
                        })
                if hourly_series:
                    domain_series = hourly_series
                    domain_series_window = "1h"
        domain_series = _downsample(domain_series, max_points=48)

    # 4. Hourly anomaly alerts, healing events, incidents & autopilot actions scoped to target
    anomalies_count = 0
    anomalies_by_domain: Counter[str] = Counter()
    timeline: List[Dict[str, Any]] = []

    if a_dir.exists():
        for af in a_dir.glob("*/alerts.json"):
            dom = af.parent.name
            rows = read_json(af, [])
            if not isinstance(rows, list):
                continue
            for r in rows:
                ep = float(r.get("epoch", 0) or 0)
                if ep < cutoff:
                    continue
                anomalies_by_domain[dom] += 1
                if target == "all" or dom == target:
                    anomalies_count += 1
                    timeline.append({
                        "ts": ep,
                        "time": str(r.get("timestamp", "")),
                        "category": "anomaly",
                        "severity": str(r.get("severity", "warning")),
                        "domain": dom,
                        "title": f"{r.get('label_tr') or r.get('metric', 'Anomaly')} ({r.get('direction', '')})",
                        "detail": f"Expected {r.get('expected', r.get('baseline_mean', 0))} -> Actual {r.get('actual', r.get('current_value', 0))} (Z={r.get('z_score', 0)})",
                    })

    healing_events = read_json(Path("/var/lib/hestia/healing/events.json"), [])
    healing_count = 0
    if isinstance(healing_events, list):
        for hev in healing_events:
            ep = _parse_iso_ts(hev.get("timestamp"))
            if ep < cutoff:
                continue
            dom = str(hev.get("domain", "") or "system")
            if target == "all" or dom == target or target in str(hev.get("service", "")):
                healing_count += 1
                timeline.append({
                    "ts": ep,
                    "time": str(hev.get("timestamp", "")),
                    "category": "healing",
                    "severity": str(hev.get("level", "info")).lower(),
                    "domain": dom,
                    "title": f"{hev.get('service', '')} ({hev.get('type', '')})",
                    "detail": str(hev.get("diagnosis", "") or hev.get("action_taken", "")),
                })

    actions_count = 0
    for act in list_actions(limit=200):
        ep = _parse_iso_ts(act.get("created_at"))
        if ep < cutoff:
            continue
        tgt = str(act.get("target", ""))
        if target == "all" or tgt == target:
            actions_count += 1
            timeline.append({
                "ts": ep,
                "time": str(act.get("created_at", "")),
                "category": str(act.get("module", "autopilot")),
                "severity": str(act.get("severity", "info")).lower(),
                "domain": tgt,
                "title": str(act.get("action_type", "")),
                "detail": str(act.get("summary", "")),
            })

    for inc in list_incidents(active_only=False):
        ep = _parse_iso_ts(inc.get("updated_at") or inc.get("created_at"))
        if ep < cutoff:
            continue
        tgt = str(inc.get("target", ""))
        if target == "all" or tgt == target:
            timeline.append({
                "ts": ep,
                "time": str(inc.get("updated_at") or inc.get("created_at", "")),
                "category": "incident",
                "severity": str(inc.get("severity", "warning")).lower(),
                "domain": tgt,
                "title": str(inc.get("title", "")),
                "detail": str(inc.get("summary", "")),
            })

    timeline.sort(key=lambda x: float(x.get("ts", 0)), reverse=True)

    # 5. Per-domain Comparative Leaderboard
    leaderboard: List[Dict[str, Any]] = []
    for dom in all_domains:
        gd = gov_map.get(dom, {})
        ls = domain_log_stats.get(dom, {})
        reqs = int(ls.get("requests", 0) or gd.get("REQ_COUNT_1H", 0) or 0)
        e4 = int(ls.get("err_4xx", 0))
        e5 = int(ls.get("err_5xx", 0))
        err_pct = round(((e4 + e5) / max(1, reqs)) * 100.0, 1) if reqs > 0 else 0.0
        bot_pct = round((int(ls.get("bot_requests", 0)) / max(1, reqs)) * 100.0, 1) if reqs > 0 else 0.0
        leaderboard.append({
            "domain": dom,
            "user": str(gd.get("USER", "")),
            "status": str(gd.get("STATUS", "active")),
            "demand_score": int(gd.get("DEMAND_SCORE", 0) or 0),
            "requests": reqs,
            "unique_ips": int(ls.get("unique_ips", 0) or gd.get("ACTIVE_USERS_1H", 0) or 0),
            "err_403": int(ls.get("err_403", 0)),
            "err_5xx": e5,
            "err_rate_pct": err_pct,
            "bot_pct": bot_pct,
            "avg_rt_ms": float(ls.get("avg_rt_ms", 0) or gd.get("AVG_RT_MS", 0) or 0),
            "ram_max": str(gd.get("MEMORY_MAX", "-")),
            "anomalies": int(anomalies_by_domain.get(dom, 0)),
            "attack_locked": dom in attack_locks,
        })
    leaderboard.sort(key=lambda r: (1 if r["attack_locked"] else 0, r["err_403"] + r["err_5xx"], r["requests"]), reverse=True)

    # 6. Top IPs & Top Paths
    top_ips = []
    web_bans = _active_web_bans()
    for ip, cnt in ip_total.most_common(15):
        top_ips.append({
            "ip": ip,
            "web_ban": _web_ban_status(ip, web_bans),
            "requests": cnt,
            "blocked": int(ip_blocked.get(ip, 0)),
            "err_5xx": int(ip_5xx.get(ip, 0)),
            "bot_hits": int(ip_bot.get(ip, 0)),
            "domains": sorted(ip_domains.get(ip, set()))[:4],
        })

    top_paths = []
    for p, cnt in path_hits.most_common(15):
        top_paths.append({
            "path": p,
            "hits": cnt,
            "errors": int(path_errors.get(p, 0)),
        })

    avg_rt_ms = round((sum(all_rts) / len(all_rts)) * 1000.0, 1) if all_rts else 0.0
    if avg_rt_ms == 0.0 and target != "all" and target in gov_map:
        avg_rt_ms = float(gov_map[target].get("AVG_RT_MS", 0) or 0)

    err_rate_pct = round(((total_4xx + total_5xx) / max(1, total_reqs)) * 100.0, 1) if total_reqs > 0 else 0.0
    bot_share_pct = round((total_bots / max(1, total_reqs)) * 100.0, 1) if total_reqs > 0 else 0.0

    return {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "domain": target,
        "period": period,
        "available_domains": all_domains,
        "kpis": {
            "total_requests": total_reqs,
            "unique_ips": len(ip_total),
            "bot_requests": total_bots,
            "bot_share_pct": bot_share_pct,
            "err_4xx": total_4xx,
            "err_5xx": total_5xx,
            "err_rate_pct": err_rate_pct,
            "avg_rt_ms": avg_rt_ms,
            "peak_ddos_score": round(peak_ddos_score, 1),
            "attack_ticks": attack_ticks,
            "anomalies_count": anomalies_count,
            "healing_count": healing_count,
            "actions_count": actions_count,
        },
        "status_distribution": dict(status_buckets),
        "ddos_series": ddos_series,
        "domain_series": domain_series,
        "domain_series_window": domain_series_window,
        "top_ips": top_ips,
        "top_paths": top_paths,
        "leaderboard": leaderboard,
        "timeline": timeline[:40],
    }
