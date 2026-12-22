#!/usr/bin/env python3
"""Turn a customer's resolved compose config into a safe one (allowlist).

usage: nexvia-customer-compose.py SRC_DIR SNAPSHOT_DIR PROJECT RELEASE \
           HOST_PORT SUBNET MEMORY_MB WANTED_PORT < config.json > safe.json

stdin is `docker compose config --format json`, rendered WITH THE CUSTOMER'S
OWN PRIVILEGES in SRC_DIR. Everything not explicitly understood here is
rejected, so new compose features are closed by default. Paths are translated
into SNAPSHOT_DIR, a root-owned copy the customer cannot change any more.
Errors go to stderr in Turkish: customers read them in the deploy log.
"""
import json
import os
import re
import sys

MAX_SERVICES = 6
NAME = re.compile(r"^[a-z0-9][a-z0-9_-]{0,39}$")
IMAGE = re.compile(r"^[a-z0-9][A-Za-z0-9._/:@-]{0,254}$")
# Copied as they are: they only affect the inside of the container.
COPY = {"command", "entrypoint", "environment", "healthcheck", "working_dir", "user",
        "stop_grace_period", "stop_signal", "init", "read_only", "hostname", "expose"}
# Harmless, but decided by the panel: ignored without an error.
IGNORE = {"container_name", "labels", "logging", "deploy", "mem_limit", "mem_reservation",
          "memswap_limit", "cpus", "cpu_shares", "cpu_quota", "cpu_period", "pids_limit",
          "restart", "cap_drop", "platform", "pull_policy", "profiles", "networks", "develop",
          "tty", "stdin_open", "shm_size", "ulimits", "scale", "attach", "annotations"}
HANDLED = {"image", "build", "volumes", "tmpfs", "ports", "depends_on", "security_opt"}
BUILD_KEYS = {"context", "dockerfile", "dockerfile_inline", "args", "target"}
BUILD_IGNORE = {"tags", "labels", "cache_from", "cache_to", "no_cache", "pull", "platforms", "shm_size"}
# Enough for the official database images (they chown and drop to their own user).
CAPS = ["CHOWN", "DAC_OVERRIDE", "FOWNER", "KILL", "NET_BIND_SERVICE", "SETGID", "SETUID"]
WEB_NAMES = ["web", "app", "frontend", "site", "nginx", "proxy", "client", "www", "api", "backend", "server"]


class Rejected(Exception):
    pass


def inside(path, root):
    return path == root or path.startswith(root + os.sep)


def translate(path, src, snap, what):
    """Map a path below SRC to the snapshot; refuse everything that leaves it."""
    path = os.path.normpath(path if os.path.isabs(path) else os.path.join(src, path))
    if not inside(path, src):
        raise Rejected(f"{what}: depo dışındaki yollar kullanılamaz")
    target = os.path.normpath(os.path.join(snap, os.path.relpath(path, src)))
    if not inside(os.path.realpath(target), snap):
        raise Rejected(f"{what}: depo dışına çıkan sembolik bağ kullanılamaz")
    return os.path.realpath(target)


def safe_build(name, build, src, snap, cache_ns):
    for key, value in build.items():
        if key not in BUILD_KEYS | BUILD_IGNORE and value:
            raise Rejected(f"{name}: build.{key} desteklenmiyor")
    context = str(build.get("context") or ".")
    if "://" in context or context.startswith("git@"):
        raise Rejected(f"{name}: uzak build context kullanılamaz")
    context = translate(context, src, snap, f"{name} build context")
    if not os.path.isdir(context):
        raise Rejected(f"{name}: build context klasörü bulunamadı")
    out = {"context": context}
    if build.get("dockerfile_inline"):
        out["dockerfile_inline"] = str(build["dockerfile_inline"])
    else:
        rel = str(build.get("dockerfile") or "Dockerfile")
        if os.path.isabs(rel):
            dockerfile = translate(rel, src, snap, f"{name} Dockerfile")
        else:
            dockerfile = os.path.realpath(os.path.join(context, rel))
        if not inside(dockerfile, snap) or not os.path.isfile(dockerfile):
            raise Rejected(f"{name}: Dockerfile bulunamadı")
        out["dockerfile"] = dockerfile
    args = build.get("args") or {}
    if not isinstance(args, dict):
        raise Rejected(f"{name}: build.args okunamadı")
    out["args"] = {str(k): "" if v is None else str(v) for k, v in args.items()}
    # RUN --mount=type=cache directories must not be shared between customers.
    out["args"]["BUILDKIT_CACHE_MOUNT_NS"] = cache_ns
    if build.get("target"):
        out["target"] = str(build["target"])
    return out


def safe_volumes(name, volumes, src, snap, named, declared):
    out = []
    for index, vol in enumerate(volumes or []):
        if not isinstance(vol, dict):
            raise Rejected(f"{name}: volume tanımı okunamadı")
        kind, target = vol.get("type"), str(vol.get("target") or "")
        if not target.startswith("/") or ".." in target.split("/"):
            raise Rejected(f"{name}: geçersiz volume hedefi")
        if kind == "tmpfs":
            out.append({"type": "tmpfs", "target": target, "tmpfs": {"size": 67108864}})
            continue
        if kind == "volume":
            source = str(vol.get("source") or f"{name}-anon{index}")
            spec = declared.get(source) or {}
            if spec.get("external") or spec.get("driver_opts") or spec.get("driver") not in (None, "", "local"):
                raise Rejected(f"volume {source}: external/driver ayarları desteklenmiyor")
        elif kind == "bind":
            path = translate(str(vol.get("source") or ""), src, snap, f"{name} volume")
            if os.path.isfile(path) or (os.path.isdir(path) and os.listdir(path)):
                # Shipped with the repo: mount read-only, the copy is immutable.
                out.append({"type": "bind", "source": path, "target": target, "read_only": True})
                continue
            # "./data:/var/lib/..." style data directory: keep it in a volume.
            source = "data-" + re.sub(r"[^a-z0-9]+", "-", os.path.relpath(path, snap).lower()).strip("-")
        else:
            raise Rejected(f"{name}: '{kind}' türü volume desteklenmiyor")
        if not re.match(r"^[A-Za-z0-9][A-Za-z0-9_.-]{0,60}$", source):
            raise Rejected(f"{name}: geçersiz volume adı")
        named[source] = {}
        out.append({"type": "volume", "source": source, "target": target,
                    "read_only": bool(vol.get("read_only"))})
    return out


def dockerfile_port(build):
    text = build.get("dockerfile_inline") or ""
    if build.get("dockerfile"):
        with open(build["dockerfile"], encoding="utf-8", errors="replace") as fh:
            text = fh.read(200_000)
    found = re.findall(r"^\s*EXPOSE\s+(\d{1,5})(?:/tcp)?\b", text, re.I | re.M)
    return int(found[-1]) if found else None


def pick_web(ports, services, wanted):
    """Choose the (service, container port) that nginx publishes."""
    if wanted:
        for svc, port in ports:
            if port == wanted:
                return svc, port
        if len(services) == 1:
            return next(iter(services)), wanted
        raise Rejected(f"{wanted} portunu yayınlayan servis yok; compose dosyasında 'ports:' tanımlayın")
    if ports:
        def rank(item):
            for i, hint in enumerate(WEB_NAMES):
                if hint in item[0]:
                    return i
            return len(WEB_NAMES)
        return sorted(ports, key=rank)[0]
    if len(services) == 1:
        svc, spec = next(iter(services.items()))
        return svc, (dockerfile_port(spec["build"]) if spec.get("build") else None) or 3000
    raise Rejected("Hangi servisin yayınlanacağı belli değil; web servisine 'ports:' ekleyin")


def convert(cfg, src, snap, project, release, host_port, subnet, memory, wanted):
    raw = cfg.get("services") or {}
    if not raw:
        raise Rejected("compose dosyasında servis yok")
    if len(raw) > MAX_SERVICES:
        raise Rejected(f"en fazla {MAX_SERVICES} servis çalıştırılabilir")
    declared = cfg.get("volumes") or {}
    services, ports, named = {}, [], {}
    share = max(128, memory // len(raw))
    for name, svc in raw.items():
        if not NAME.match(name):
            raise Rejected(f"geçersiz servis adı: {name[:40]}")
        for key, value in svc.items():
            if key in COPY | IGNORE | HANDLED or not value:
                continue
            raise Rejected(f"{name}: '{key}' güvenlik nedeniyle desteklenmiyor")
        for opt in svc.get("security_opt") or []:
            if not str(opt).startswith("no-new-privileges"):
                raise Rejected(f"{name}: security_opt desteklenmiyor")
        out = {k: svc[k] for k in COPY if svc.get(k) is not None}
        if svc.get("build"):
            out["build"] = safe_build(name, svc["build"], src, snap, project)
            out["image"] = f"{project}-{name}:{release}"
            out["pull_policy"] = "never"
        else:
            image = str(svc.get("image") or "")
            if not IMAGE.match(image) or image.startswith(("nxc-", "nexvia-")):
                raise Rejected(f"{name}: geçersiz imaj adı")
            out["image"] = image
        out["volumes"] = safe_volumes(name, svc.get("volumes"), src, snap, named, declared)
        tmpfs = svc.get("tmpfs") or []
        for entry in [tmpfs] if isinstance(tmpfs, str) else tmpfs:
            out["volumes"].append({"type": "tmpfs", "target": str(entry).split(":")[0],
                                   "tmpfs": {"size": 67108864}})
        deps = svc.get("depends_on") or {}
        if deps:
            out["depends_on"] = {
                d: {"condition": (o or {}).get("condition", "service_started")} for d, o in deps.items()}
        for port in svc.get("ports") or []:
            if port.get("protocol", "tcp") == "tcp" and port.get("target"):
                ports.append((name, int(port["target"])))
        out.update({
            "restart": "unless-stopped",
            "cap_drop": ["ALL"], "cap_add": CAPS,
            "security_opt": ["no-new-privileges:true"],
            "mem_limit": f"{share}m", "memswap_limit": f"{share}m",
            "cpus": 1.0, "pids_limit": 256,
            "logging": {"driver": "json-file", "options": {"max-size": "10m", "max-file": "3"}},
            "labels": {"nexvia.customer": project},
        })
        services[name] = out
    web, target = pick_web(ports, services, wanted)
    services[web]["ports"] = [{"target": target, "published": str(host_port),
                               "host_ip": "127.0.0.1", "protocol": "tcp"}]
    env = services[web].setdefault("environment", {})
    if isinstance(env, dict) and services[web].get("build"):
        env.setdefault("PORT", str(target))
    return {"name": project, "services": services, "volumes": named,
            "networks": {"default": {"ipam": {"config": [{"subnet": subnet}]}}}}


def main():
    src, snap, project, release, host_port, subnet, memory, wanted = sys.argv[1:9]
    try:
        safe = convert(json.load(sys.stdin), os.path.normpath(src), os.path.realpath(snap),
                       project, release, int(host_port), subnet, int(memory), int(wanted or 0))
    except Rejected as err:
        sys.exit(f"Docker yapılandırması reddedildi: {err}")
    except (ValueError, TypeError, AttributeError, KeyError) as err:
        sys.exit(f"Docker yapılandırması okunamadı ({type(err).__name__})")
    json.dump(safe, sys.stdout, indent=1)


if __name__ == "__main__":
    main()
