"""Shared offset-based, timezone-aware Nginx log reader and Linux system telemetry.

Fixes critical bugs found across NexviaCP engines:
1. Proper %z timezone-aware datetime parsing (works on UTC+3 / any local TZ).
2. Handles both quoted ("200") and unquoted (200) status/bytes in Hestia Nginx logs.
3. Byte-offset + inode incremental tailing (avoids full-file rereads every minute).
4. Correct space-separated Linux PSI (/proc/pressure/{cpu,memory}) parsing.
"""

from __future__ import annotations

import os
import re
import subprocess
from collections import Counter
from dataclasses import dataclass
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Dict, Iterable, List, Optional, Tuple

from .policy import atomic_write_json, file_lock, get_state_dir, read_json

# Hestia emits both quoted and native (unquoted) request formats.
LOG_PREFIX = r'^(?P<ip>\S+)\s+\S+\s+\S+\s+\[(?P<ts>[^\]]+)\]\s+'
LOG_STATUS = (
    r'"?(?P<status>\d{3})"?\s+'
    r'"?(?P<bytes>\d+|-)"?'
    r'(?:\s+"(?P<ref>[^"]*)"\s+"(?P<ua>[^"]*)")?'
)
LOG_LINE_RE = re.compile(
    LOG_PREFIX + r'"(?P<method>[A-Z]+)\s+(?P<uri>\S+)(?:\s+HTTP/[^"]*)?"\s+' + LOG_STATUS
)
NATIVE_REQUEST_RE = re.compile(
    LOG_PREFIX + r'"?(?P<method>[A-Z]+)\s+(?P<uri>\S+)(?:\s+HTTP/[^"\s]*)?"?\s+'
    + LOG_STATUS + r'(?:\s+"[^"]*"\s+(?P<request_time>\d+(?:\.\d+)?)(?=\s|$))?'
)
RT_RE = re.compile(r'(?:^|\s)rt=([0-9.]+)')

BOT_UA_RE = re.compile(
    r'(bot|crawl|spider|slurp|bingpreview|ahrefs|semrush|mj12|dotbot|bytespider|'
    r'gptbot|claudebot|anthropic|ccbot|yandex|baidu|petalbot|facebookexternalhit|'
    r'python-requests|curl/|wget/|go-http-client|scrapy|nikto|sqlmap|masscan|nmap|'
    r'l9scan|dataprovider|scanner|internetmeasurement|censys|shodan|zgrab|nuclei|'
    r'httpx|wpscan|acunetix|nessus|qualys|adsbot|googleother|meta-externalagent|'
    r'oai-searchbot|amazonbot|applebot|barkrowler|blexbot|sogou|duckduck)',
    re.IGNORECASE,
)

STATIC_EXT_RE = re.compile(
    r'\.(css|js|mjs|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|eot|map|mp4|webm|pdf)(\?|$)',
    re.IGNORECASE,
)


@dataclass
class ParsedLogEvent:
    ip: str
    ts_utc: float
    method: str
    uri: str
    status: int
    body_bytes: int
    user_agent: str
    response_time: Optional[float] = None
    is_bot: bool = False
    is_static: bool = False


def parse_nginx_timestamp(ts_str: str) -> Optional[float]:
    """Parse Nginx timestamp like '09/Dec/2026:16:10:05 +0300' into UTC epoch seconds."""
    ts_str = ts_str.strip()
    try:
        dt = datetime.strptime(ts_str, "%d/%b/%Y:%H:%M:%S %z")
        return dt.astimezone(timezone.utc).timestamp()
    except ValueError:
        pass
    # Fallback if timezone offset omitted: assume local system timezone
    try:
        local_tz = datetime.now().astimezone().tzinfo
        dt = datetime.strptime(ts_str, "%d/%b/%Y:%H:%M:%S").replace(tzinfo=local_tz)
        return dt.astimezone(timezone.utc).timestamp()
    except ValueError:
        return None


def parse_nginx_line(line: str, *, include_native_request: bool = False) -> Optional[ParsedLogEvent]:
    pattern = NATIVE_REQUEST_RE if include_native_request else LOG_LINE_RE
    m = pattern.match(line)
    if not m:
        return None
    ts_utc = parse_nginx_timestamp(m.group("ts"))
    if ts_utc is None:
        return None
    status = int(m.group("status"))
    raw_bytes = m.group("bytes")
    body_bytes = int(raw_bytes) if raw_bytes and raw_bytes.isdigit() else 0
    ua = m.group("ua") or ""
    uri = m.group("uri") or "/"
    rt_match = RT_RE.search(line)
    raw_rt = rt_match.group(1) if rt_match else m.groupdict().get("request_time")
    rt = float(raw_rt) if raw_rt is not None else None
    return ParsedLogEvent(
        ip=m.group("ip"),
        ts_utc=ts_utc,
        method=m.group("method"),
        uri=uri,
        status=status,
        body_bytes=body_bytes,
        user_agent=ua,
        response_time=rt,
        is_bot=bool(BOT_UA_RE.search(ua)) if ua else False,
        is_static=bool(STATIC_EXT_RE.search(uri)),
    )


def tail_file_incremental(
    log_path: Path,
    consumer_id: str,
    max_initial_bytes: int = 2 * 1024 * 1024,
    max_read_bytes: int = 4 * 1024 * 1024,
) -> List[str]:
    """Read only newly appended lines since last call for consumer_id.

    Handles log rotation (inode change or file truncation) cleanly without rereading huge files.
    """
    if not log_path.exists() or not log_path.is_file():
        return []

    st = log_path.stat()
    inode = st.st_ino
    size = st.st_size
    key = f"{consumer_id}::{log_path}"

    offsets_file = get_state_dir() / "offsets.json"
    with file_lock("offsets"):
        offsets: Dict[str, Dict[str, int]] = read_json(offsets_file, {})
        prev = offsets.get(key)
        if prev and prev.get("inode") == inode and prev.get("offset", 0) <= size:
            start = int(prev["offset"])
        else:
            # First run or rotated/truncated file: tail from recent window
            start = max(0, size - max_initial_bytes)

        if size - start > max_read_bytes:
            start = size - max_read_bytes

        lines: List[str] = []
        new_offset = start
        try:
            with log_path.open("rb") as fh:
                fh.seek(start)
                if start > 0:
                    # Drop partial leading line if we jumped into middle of file
                    if not prev or prev.get("inode") != inode or prev.get("offset", 0) != start:
                        fh.readline()
                begin = fh.tell()
                chunk = fh.read(max_read_bytes)
                # nginx may be in the middle of a line: leave it for the next call
                chunk = chunk[:chunk.rfind(b"\n") + 1]
                new_offset = begin + len(chunk)
            if chunk:
                lines = chunk.decode("utf-8", errors="replace").splitlines()
        except OSError:
            return []

        offsets[key] = {"inode": inode, "offset": new_offset}
        atomic_write_json(offsets_file, offsets)
        return lines


def read_recent_log_events(
    log_path: Path,
    window_sec: int,
    now_utc: Optional[float] = None,
    max_tail_bytes: int = 2 * 1024 * 1024,
    *,
    include_native_request: bool = False,
) -> List[ParsedLogEvent]:
    """Read tail of a log file and return events within [now - window_sec, now + 5]."""
    if not log_path.exists() or not log_path.is_file():
        return []
    now = now_utc if now_utc is not None else datetime.now(timezone.utc).timestamp()
    cutoff = now - window_sec
    upper = now + 10.0  # tiny clock-skew tolerance

    try:
        info = log_path.stat()
        if info.st_mtime < cutoff:
            return []  # nothing was written inside the window
        start = max(0, info.st_size - max_tail_bytes)
        with log_path.open("rb") as fh:
            fh.seek(start)
            if start > 0:
                fh.readline()
            data = fh.read()
    except OSError:
        return []

    events: List[ParsedLogEvent] = []
    for raw_line in data.decode("utf-8", errors="replace").splitlines():
        ev = parse_nginx_line(raw_line, include_native_request=include_native_request)
        if ev is not None and cutoff <= ev.ts_utc <= upper:
            events.append(ev)
    return events


def parse_psi_text(text: str, metric: str = "avg60", level: str = "some") -> float:
    """Parse Linux /proc/pressure/* content (space-separated format).

    Example line:
        some avg10=1.25 avg60=0.80 avg300=0.40 total=12345
        full avg10=0.10 avg60=0.05 avg300=0.02 total=678
    """
    target_prefix = f"{metric}="
    for raw_line in text.splitlines():
        parts = raw_line.strip().split()
        if not parts or parts[0] != level:
            continue
        for token in parts[1:]:
            if token.startswith(target_prefix):
                try:
                    return float(token.split("=", 1)[1])
                except ValueError:
                    return 0.0
    return 0.0


def read_linux_psi(resource: str = "cpu", metric: str = "avg60", level: str = "some") -> float:
    """Read /proc/pressure/{cpu,memory,io} safely (returns 0.0 on non-Linux or unsupported kernels)."""
    p = Path(f"/proc/pressure/{resource}")
    try:
        if not p.exists():
            return 0.0
        return parse_psi_text(p.read_text(encoding="utf-8"), metric=metric, level=level)
    except OSError:
        return 0.0


def read_host_memory_mb() -> Dict[str, int]:
    """Read host RAM stats from /proc/meminfo in MB."""
    meminfo = Path("/proc/meminfo")
    info: Dict[str, int] = {}
    try:
        for line in meminfo.read_text(encoding="utf-8").splitlines():
            parts = line.split(":")
            if len(parts) != 2:
                continue
            k = parts[0].strip()
            v = parts[1].strip().split()[0]
            if v.isdigit():
                info[k] = int(v) // 1024
    except OSError:
        return {"total_mb": 0, "available_mb": 0, "used_mb": 0, "used_pct": 0}

    total = info.get("MemTotal", 0)
    avail = info.get("MemAvailable", info.get("MemFree", 0))
    used = max(0, total - avail)
    used_pct = int(round((used / total) * 100)) if total > 0 else 0
    return {
        "total_mb": total,
        "available_mb": avail,
        "used_mb": used,
        "used_pct": used_pct,
    }


def read_loadavg() -> Tuple[float, float, float]:
    try:
        return os.getloadavg()
    except OSError:
        return (0.0, 0.0, 0.0)


def read_syn_recv_count() -> int:
    try:
        res = subprocess.run(
            ["ss", "-H", "-t", "state", "syn-recv"],
            capture_output=True,
            text=True,
            timeout=3,
            check=False,
        )
        if res.returncode != 0:
            return 0
        return sum(1 for ln in res.stdout.splitlines() if ln.strip())
    except Exception:
        return 0


def summarize_domain_events(events: Iterable[ParsedLogEvent]) -> Dict[str, Any]:
    """Compute traffic, error, bot, status, and top-offender metrics from parsed events."""
    total = 0
    err_4xx = 0
    err_403 = 0
    err_429 = 0
    err_5xx = 0
    bot_reqs = 0
    static_reqs = 0
    total_bytes = 0
    ips: Counter[str] = Counter()
    waf_offenders: Counter[str] = Counter()
    rts: List[float] = []

    for ev in events:
        total += 1
        total_bytes += ev.body_bytes
        ips[ev.ip] += 1
        if ev.is_bot:
            bot_reqs += 1
        if ev.is_static:
            static_reqs += 1
        if 400 <= ev.status < 500:
            err_4xx += 1
            if ev.status == 403:
                err_403 += 1
                waf_offenders[ev.ip] += 1
            elif ev.status == 429:
                err_429 += 1
                waf_offenders[ev.ip] += 1
        elif ev.status >= 500:
            err_5xx += 1
        if ev.response_time is not None:
            rts.append(ev.response_time)

    avg_rt = (sum(rts) / len(rts)) if rts else 0.0
    p95_rt = 0.0
    if rts:
        rts_sorted = sorted(rts)
        idx = min(len(rts_sorted) - 1, int(len(rts_sorted) * 0.95))
        p95_rt = rts_sorted[idx]

    return {
        "requests": total,
        "err_4xx": err_4xx,
        "err_403": err_403,
        "err_429": err_429,
        "err_5xx": err_5xx,
        "bot_requests": bot_reqs,
        "static_requests": static_reqs,
        "bytes": total_bytes,
        "unique_ips": len(ips),
        "avg_rt": round(avg_rt, 4),
        "p95_rt": round(p95_rt, 4),
        "top_ips": ips.most_common(10),
        "waf_offenders": waf_offenders.most_common(15),
    }
