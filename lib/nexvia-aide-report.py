#!/usr/bin/env python3
"""Turn an AIDE report into the list of changes nobody can account for.

usage: nexvia-aide-report.py AIDE_OUTPUT REPORT_JSON MAIL_TEXT DATABASE EXIT_CODE

A change is explained when the file is exactly what an installed Debian package or
the NexviaCP source tree ships. Everything else is listed for the administrator.
Prints: STATUS LEVEL ADDED REMOVED CHANGED EXPLAINED
"""
import datetime
import functools
import hashlib
import json
import os
import re
import subprocess
import sys

HESTIA = os.environ.get("HESTIA", "/usr/local/hestia")
ENTRY = re.compile(r"^([a-zA-Z?!][^:/]*): (/.*)$")
PANEL = re.compile(rf"^{re.escape(HESTIA)}/((?:bin|func|lib|web|install)/.*)$")
# Changes here let somebody in or keep them in
SENSITIVE = re.compile(
    r"^/(etc/(sudoers|ssh/|pam\.d/|cron|crontab|systemd/|ld\.so|profile|rc\.local|init\.d/)"
    r"|usr/s?bin/|usr/lib/|usr/local/s?bin/|root/|home/|var/spool/cron/|boot/)")


def parse(text):
    """[(kind, path)] from the entry lists of an AIDE text report."""
    found = []
    for line in text.split("\nDetailed information about changes")[0].splitlines():
        match = ENTRY.match(line)
        if not match:
            continue
        flags, path = match.groups()
        kind = "added" if "+++" in flags else "removed" if "---" in flags else "changed"
        # AIDE writes unusual characters as %XX
        found.append((kind, re.sub(r"%([0-9A-Fa-f]{2})", lambda m: chr(int(m[1], 16)), path)))
    return found


def digest(path, algorithm):
    try:
        with open(path, "rb") as handle:
            return hashlib.file_digest(handle, algorithm).hexdigest() if hasattr(hashlib, "file_digest") \
                else hashlib.new(algorithm, handle.read()).hexdigest()
    except OSError:
        return None


@functools.lru_cache(None)
def package_sums():
    """{path: {md5}} of every installed package, conffiles included."""
    sums = {}
    info = "/var/lib/dpkg/info"
    try:
        names = [n for n in os.listdir(info) if n.endswith(".md5sums")]
    except OSError:
        return sums
    for name in names:
        with open(os.path.join(info, name), errors="replace") as handle:
            for line in handle:
                md5, _, path = line.rstrip("\n").partition("  ")
                sums.setdefault("/" + path, set()).add(md5)
    with open("/var/lib/dpkg/status", errors="replace") as handle:
        for line in handle:
            match = re.match(r"^ (/\S+) ([0-9a-f]{32})", line)
            if match:
                sums.setdefault(match[1], set()).add(match[2])
    return sums


@functools.lru_cache(None)
def package_paths():
    """Every path (links and directories too) that belongs to a package."""
    paths = set()
    info = "/var/lib/dpkg/info"
    for name in os.listdir(info) if os.path.isdir(info) else []:
        if name.endswith(".list"):
            with open(os.path.join(info, name), errors="replace") as handle:
                paths.update(handle.read().split("\n"))
    return paths


@functools.lru_cache(None)
def ucf_paths():
    """Configuration files that packages install through ucf (PHP modules, for example)."""
    try:
        with open("/var/lib/ucf/registry", errors="replace") as handle:
            return {line.split()[1] for line in handle if len(line.split()) > 1}
    except OSError:
        return set()


@functools.lru_cache(None)
def shipped_sums():
    return set().union(*package_sums().values())


def installed_by_ucf(path):
    """Registered by a package and still exactly as some package ships it."""
    return re.sub(r"\.(ucf|dpkg)-(dist|new|old)$", "", path) in ucf_paths() and digest(path, "md5") in shipped_sums()


def names_of(path):
    """/usr/bin/x is packaged as /bin/x on systems with merged /usr."""
    return [path] + ([path[4:]] if re.match(r"^/usr/(s?bin|lib)/", path) else [])


@functools.lru_cache(None)
def packages_changed_since(moment):
    """Did apt/dpkg install, upgrade or remove anything after MOMENT?"""
    for name in ("/var/log/dpkg.log", "/var/log/dpkg.log.1"):
        try:
            with open(name, errors="replace") as handle:
                for line in handle:
                    if re.match(r"^\S+ \S+ (install|upgrade|remove|purge) ", line) and \
                            datetime.datetime.strptime(line[:19], "%Y-%m-%d %H:%M:%S").timestamp() > moment:
                        return True
        except (OSError, ValueError):
            continue
    return False


@functools.lru_cache(None)
def source_dir():
    try:
        with open(os.path.join(HESTIA, "data/aide/source")) as handle:
            path = handle.read().strip()
    except OSError:
        return None
    # Only a tree that root alone can write proves anything
    if path and os.path.isdir(path) and os.stat(path).st_uid == 0 and not os.stat(path).st_mode & 0o022:
        return path
    return None


def explained(kind, path, since):
    if os.path.isdir(path) and not os.path.islink(path) and not os.stat(path).st_mode & 0o022:
        return True  # its files are reported on their own
    panel = PANEL.match(path)
    if panel:
        source = source_dir()
        if not source:
            return False
        original = os.path.join(source, panel[1])
        if kind == "removed":
            return not os.path.lexists(original)
        return os.path.isfile(original) and digest(original, "sha256") == digest(path, "sha256")
    if kind == "removed" or path.startswith("/boot/") or os.path.islink(path):
        # No content to compare: accept what package operations usually touch
        usual = path.startswith(("/boot/", "/usr/bin/", "/usr/sbin/", "/usr/lib/", "/etc/alternatives/", "/etc/rc")) \
            or any(name in package_paths() for name in names_of(path)) \
            or (os.path.islink(path) and any(n in package_paths() for n in names_of(os.path.realpath(path)))) \
            or (os.path.islink(path) and installed_by_ucf(os.path.realpath(path)))
        return usual and packages_changed_since(since)
    if os.path.isfile(path) and os.stat(path).st_mode & 0o6000 and kind == "changed":
        # A setuid bit is not part of the package's checksum
        return any(digest(path, "md5") in package_sums().get(n, ()) for n in names_of(path)) \
            and packages_changed_since(since)
    return any(digest(path, "md5") in package_sums().get(name, ()) for name in names_of(path)) or installed_by_ucf(path)


def main():
    output, report_file, mail_file, database, code = sys.argv[1:6]
    code = int(code)
    with open(output, errors="replace") as handle:
        text = handle.read()
    since = os.stat(database).st_mtime if os.path.exists(database) else 0
    entries = parse(text)
    open_, known = [], 0
    for kind, path in entries:
        if explained(kind, path, since):
            known += 1
        else:
            open_.append((kind, path))
    count = {k: sum(1 for kind, _ in open_ if kind == k) for k in ("added", "removed", "changed")}
    # AIDE returns 1..7 for differences; 124 comes from timeout(1)
    status = "timeout" if code == 124 else "error" if code > 7 or (code and not entries) \
        else "changes" if open_ else "clean"
    open_.sort(key=lambda e: (not SENSITIVE.match(e[1]), e[1]))
    level = "CRITICAL" if any(SENSITIVE.match(path) for _, path in open_) else "WARNING"

    words = {"added": "eklendi", "removed": "silindi", "changed": "değişti"}
    lines = [f"{words[kind]}: {path}" for kind, path in open_]
    report = {
        "date": datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S"), "ok": status == "clean",
        "status": status, **count, "explained": known, "files": lines[:200],
        "details_trimmed": "\n".join(lines[:100]) or text[-2000:] if status != "clean" else "",
    }
    with open(report_file + ".tmp", "w") as handle:
        json.dump(report, handle, indent=2, ensure_ascii=False)
    os.replace(report_file + ".tmp", report_file)
    with open(mail_file, "w") as handle:
        handle.write(f"Son kontrolden beri açıklanamayan {len(open_)} dosya değişikliği var.\n\n")
        handle.write("\n".join(lines[:40]))
        if len(lines) > 40:
            handle.write(f"\n... ve {len(lines) - 40} dosya daha (v-list-sys-aide)")
        handle.write(f"\n\nPaket veya panel güncellemesinden gelen {known} değişiklik sayılmadı. "
                     "Bunları siz veya bir ajan yaptıysa işlem gerekmez; aynı değişiklik tekrar bildirilmez.\n")
    print(status, level, count["added"], count["removed"], count["changed"], known)


if __name__ == "__main__":
    main()
