"""Daily administrator digest for NexviaCP."""

import json
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from .ban_log import recently_banned_ips
from .correlator import build_unified_status
from .executor import _hestia_bin, _run_cmd
from .policy import atomic_write_json, file_lock, get_hestia_dir, get_state_dir, read_json

ISTANBUL = ZoneInfo("Europe/Istanbul")


def _timestamp(value: str) -> float:
    try:
        return datetime.fromisoformat(value).timestamp()
    except (TypeError, ValueError):
        return 0


def _traffic(start: float, end: float) -> tuple[int, int, int, int, int]:
    totals = dict.fromkeys(("requests", "error_4xx", "error_5xx"), 0)
    sites = samples = 0
    for path in (get_hestia_dir() / "data" / "anomalies").glob("*/metrics.json"):
        rows = read_json(path, [])
        if not isinstance(rows, list):
            continue
        measured = [row for row in rows if start <= _timestamp(row.get("timestamp")) < end]
        sites += bool(measured)
        samples += len(measured)
        for row in measured:
            for key in totals:
                totals[key] += int(row.get(key, 0) or 0)
    return totals["requests"], totals["error_4xx"], totals["error_5xx"], sites, samples


def _build_summary(now: datetime) -> tuple[str, dict]:
    end = now.timestamp()
    start = end - 86400
    # Hourly counters only represent complete intervals.
    hour = now.replace(minute=0, second=0, microsecond=0).timestamp()
    requests, err4, err5, sites, samples = _traffic(hour - 86400, hour)
    banned = recently_banned_ips(get_hestia_dir() / "log", start, end)
    snapshot = build_unified_status()
    subs = snapshot["subsystems"]
    scores = snapshot["scores"]
    aide, cves, certs = (subs[name] for name in ("aide", "cves", "certs"))
    events = read_json(Path("/var/lib/hestia/healing/events.json"), [])
    repairs = [
        event for event in (events if isinstance(events, list) else [])
        if start <= _timestamp(event.get("timestamp")) <= end and event.get("status") != "OBSERVED"
    ]
    php_status = (
        f"{cves['php_vulnerable_count']} doğrulanmamış PHP çalışma zamanı"
        if cves["php_audit_known"] else "PHP denetim kaydı yok"
    )
    aide_status = {
        "initializing": "İşlem sürüyor",
        "baseline_ready": "Referans hazır",
        "pending_init": "Referans bekleniyor",
        "unconfigured": "Kurulu değil",
        "clean": "Temiz",
        "changes": "Dosya değişiklikleri var",
        "error": "Kontrol başarısız",
        "timeout": "Kontrol zaman aşımına uğradı",
    }.get(aide["status"], aide["status"])
    lines = [
        f"Son 24 saatte engellenen benzersiz IP: {len(banned)}",
        f"Web trafiği (son 24 tamamlanmış saat): {requests} istek, {err4} HTTP 4xx, {err5} HTTP 5xx",
        f"Ölçüm kapsamı: {sites} site, {samples} site-saat kaydı",
        f"Sağlık: {scores['health_score']}/100 | Kalkan: {scores['shield_score']}/100",
        f"AIDE: {aide_status} (+{aide['added']} / ~{aide['changed']} / -{aide['removed']})",
        (f"CVE: {cves['security_updates_count']} sistem yaması, {php_status}"
         if cves["checked_at"] else "CVE: Son tarama kaydı yok"),
        (f"SSL: {certs['total']} sertifika, {certs['expiring_14d']} süresi dolmuş veya 14 gün içinde dolacak"
         if certs["checked_at"] else "SSL: Son kontrol kaydı yok"),
        f"Malware bulguları: {subs['malware']['total_threats']}",
        f"Açık kritik anomali: {subs['anomalies']['critical_count']}",
        f"Oto-onarım kayıtları: {len(repairs)}",
    ]
    repair_lines = [
        f"• {event.get('service', '')} [{event.get('status', '')}] {str(event.get('action_taken', ''))[:300]}"
        for event in repairs[:15]
    ]
    if len(repairs) > 15:
        repair_lines.append(f"Diğer {len(repairs) - 15} kayıt Otopilot → Oto-Onarım ekranında.")
    cards = {
        "IP_ENGELLERI": str(len(banned)),
        "ISTEK_VE_HATALAR": (
            f"{requests:,} istek · {err4:,} 4xx · {err5:,} 5xx".replace(",", ".")
            if samples else "Ölçüm kaydı yok"
        ),
        "SAGLIK_SKORU": f"{scores['health_score']}/100",
        "KALKAN_SKORU": f"{scores['shield_score']}/100",
        "AIDE_DURUMU": lines[4].removeprefix("AIDE: "),
        "CVE_DURUMU": lines[5].removeprefix("CVE: "),
        "SSL_DURUMU": lines[6].removeprefix("SSL: "),
        "ONARIM_KAYITLARI": "\n".join(repair_lines) if repair_lines else "Son 24 saatte onarım kaydı yok.",
    }
    cards["KAPSAM"] = f"Web trafiği son 24 tamamlanmış saati kapsar. {sites} site, {samples} site-saat kaydı."
    return "\n".join([*lines, *repair_lines]), cards


def run_digest(dry_run: bool = False) -> dict:
    now = datetime.now(ISTANBUL)
    day = now.date().isoformat()
    title = f"[NexviaCP] Günlük yönetici özeti · {day}"
    if dry_run:
        message, cards = _build_summary(now)
        return {"status": "preview", "subject": title, "message": message, "cards": cards}

    path = get_state_dir() / "digest.json"
    with file_lock("digest", blocking=False) as acquired:
        if not acquired:
            return {"status": "busy"}
        if read_json(path, {}).get("sent_day") == day:
            return {"status": "already_sent"}

        message, cards = _build_summary(now)
        rc, output = _run_cmd(
            [_hestia_bin("v-send-sys-notification"), title, message, "INFO", "",
             "autopilot_digest", json.dumps({"cards": cards}, ensure_ascii=False)],
            timeout=45,
        )
        if rc:
            return {"status": "failed", "detail": output}
        if not output.startswith("[+] SUCCESS:"):
            return {"status": "skipped", "detail": output}
        atomic_write_json(path, {"sent_day": day})
        return {"status": "sent", "day": day}
