#!/usr/bin/env python3
"""Decide which cloud backups v-backup-cloud-sync removes.

nexvia-backup-retention.py LISTING KEEP MODE SCOPE USER [LOCAL]

LISTING is the output of "rclone lsjson -R". Prints the paths to delete.
With LOCAL (lines of "PATH<TAB>MTIME" for archives still on the server) it prints
the local archives that would be deleted right after their upload instead, so
that the sync does not encrypt and send them every night for nothing.
"""

import collections
import datetime
import json
import os
import re
import sys

SUFFIXES = (".tar", ".tar.aes", ".tar.enc", ".tar.gz", ".tar.gz.aes")


def backup_date(name, modtime):
    m = re.search(r"\.(\d{4})-(\d{2})-(\d{2})_\d{2}-\d{2}-\d{2}\.", name)
    try:
        if m:
            return datetime.date(*map(int, m.groups()))
        return datetime.date.fromisoformat((modtime or "")[:10])
    except ValueError:
        return None


def gfs_keep(rows, today):
    """7 daily + 4 weekly + 1 monthly. rows: [(date, name, path)], newest first.

    A week or month is represented by its first backup. That choice does not change
    from one night to the next; "the newest of the week" would, and the backup kept
    yesterday would be deleted today.
    """
    keep = {rows[0][2]}
    days = set()
    first_of_week = {}
    first_of_month = {}
    for date, _, path in rows:
        age = (today - date).days
        if age <= 6 and date not in days:
            days.add(date)
            keep.add(path)
        # newest first: the last assignment is the oldest one
        first_of_week[date.isocalendar()[:2]] = (age, path)
        first_of_month[(date.year, date.month)] = path
    weekly = [first_of_week[w] for w in sorted(first_of_week, reverse=True)]
    keep.update([path for age, path in weekly if 7 <= age <= 34][:4])
    month = first_of_month.get((today.year, today.month))
    if month:
        keep.add(month)
    return keep


def prune(items, keep_count, mode, scope, scope_user, today):
    by_owner = collections.defaultdict(list)
    for item in items:
        path = item.get("Path") or ""
        name = item.get("Name") or os.path.basename(path)
        if not name.endswith(SUFFIXES):
            continue
        if scope == "user" and not name.startswith(scope_user + "."):
            continue
        owner = "docker-apps-configs" if name.startswith("docker-apps-configs.") else name.split(".", 1)[0]
        by_owner[owner].append((backup_date(name, item.get("ModTime")), name, path))
    out = []
    for rows in by_owner.values():
        if any(date is None for date, _, _ in rows):
            continue  # unreadable date: delete nothing of this owner
        # The name carries the time of the backup; ModTime of an encrypted copy is
        # the time of its upload.
        rows.sort(key=lambda r: (r[0], r[1]), reverse=True)
        if mode == "gfs":
            keepers = gfs_keep(rows, today)
        else:
            keepers = {path for _, _, path in rows[:keep_count]}
        out.extend(path for _, _, path in rows if path not in keepers)
    return out


def main(argv):
    listing, keep_count, mode, scope, scope_user = argv[:5]
    try:
        with open(listing, encoding="utf-8") as fh:
            items = json.load(fh)
    except (OSError, ValueError):
        items = []
    if not isinstance(items, list):
        items = []
    today = datetime.date.today()
    if len(argv) < 6:
        print("\n".join(prune(items, int(keep_count), mode, scope, scope_user, today)))
        return
    known = {item.get("Path") for item in items}
    local = set()
    with open(argv[5], encoding="utf-8") as fh:
        for line in fh:
            path, _, mtime = line.rstrip("\n").partition("\t")
            local.add(path)
            if path not in known:
                items.append({"Path": path, "ModTime": mtime})
    print("\n".join(p for p in prune(items, int(keep_count), mode, scope, scope_user, today) if p in local))


if __name__ == "__main__":
    main(sys.argv[1:])
