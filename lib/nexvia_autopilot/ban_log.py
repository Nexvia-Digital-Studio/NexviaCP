"""Read recorded firewall bans across activity log rotations."""

import gzip
import re
from datetime import datetime
from pathlib import Path

BAN_EVENT = re.compile(
    r"DATE='([^']+)' TIME='([^']+)'.* CATEGORY='Firewall' MESSAGE='Banned IP address ([0-9a-fA-F:./]+)\.'"
)


def recently_banned_ips(log_dir: Path, start: float, end: float) -> set[str]:
    ips = set()
    for path in log_dir.glob("activity.log*"):
        if not re.fullmatch(r"activity\.log(?:\.\d+(?:\.gz)?)?", path.name):
            continue
        try:
            if path.stat().st_mtime < start:
                continue
            open_log = gzip.open if path.suffix == ".gz" else open
            with open_log(path, "rt", encoding="utf-8", errors="replace") as log:
                for line in log:
                    match = BAN_EVENT.search(line)
                    if not match:
                        continue
                    day, clock, ip = match.groups()
                    try:
                        stamp = datetime.fromisoformat(f"{day}T{clock}").timestamp()
                    except ValueError:
                        continue
                    if start <= stamp <= end:
                        ips.add(ip)
        except FileNotFoundError:
            # Log rotated between listing and opening.
            continue
    return ips
