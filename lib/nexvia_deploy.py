#!/usr/bin/env python3
"""Customer deploy engine: git repository -> build -> health check -> live.

Runs as root, called by the v-*-web-domain-deploy scripts after they verified
USER and DOMAIN. Rules that keep it safe:

* Customer code, git and file access inside the home always run as the
  customer (setpriv / systemd-run). Root never follows paths they control.
* The state directory is root-only. The customer's git token is stored there
  and only ever passed through the environment of git itself.
* The live release is not touched before the new one has answered HTTP.

Contract and layout: specs/002-customer-deploy/spec.md
"""
import contextlib
import fcntl
import hashlib
import hmac
import ipaddress
import json
import os
import pwd
import re
import secrets
import shlex
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.parse
import http.client

HESTIA = os.environ.get("HESTIA", "/usr/local/hestia")
HOMEDIR = os.environ.get("HOMEDIR", "/home")
BIN = os.path.join(HESTIA, "bin")
UNIT_DIR = "/etc/systemd/system"
NODE_DIR = "/opt/nexvia/node"
PORT_LOCK = "/run/lock/nexvia-app-port.lock"
NODE_MAJORS = ("20", "22", "24")
TYPES = ("auto", "node", "static", "php", "dotnet", "python", "docker")
TEMPLATES = {"node": "node-js", "python": "node-js", "dotnet": "dotnet", "docker": "docker-app"}
FIELDS = ("REPO", "BRANCH", "APP_TYPE", "ROOT_DIR", "INSTALL_CMD", "BUILD_CMD", "START_CMD",
          "OUTPUT_DIR", "NODE_VERSION", "PORT", "PERSIST")
# Folders that hold the front controller when index.php is not in the root.
PUBLIC_DIRS = ("public", "web", "webroot")
KEEP_RELEASES = 3
LOG_LIMIT = 2_000_000
LOG_TAIL = 65536
READ_LIMIT = 4 * 1024 * 1024
BUILD_TIMEOUT = 900
# Owned by the panel; a value in .env must not replace them.
RESERVED_ENV = {"PORT", "HOST", "HOSTNAME", "ASPNETCORE_URLS", "PATH", "HOME", "USER", "LOGNAME", "SHELL"}
# Languages without a native runtime here; they work with a Dockerfile.
DOCKER_ONLY = {"go.mod": "Go", "Cargo.toml": "Rust", "Gemfile": "Ruby", "pom.xml": "Java", "build.gradle": "Java",
               "build.gradle.kts": "Kotlin/Java", "mix.exs": "Elixir", "deno.json": "Deno"}


class DeployError(Exception):
    """Message is shown to the customer (Turkish)."""


# --------------------------------------------------------------- basics ----

def run(cmd, **kw):
    kw.setdefault("text", True)
    kw.setdefault("stdout", subprocess.PIPE)
    kw.setdefault("stderr", subprocess.STDOUT)
    return subprocess.run(cmd, **kw)


def copy_output(src, log, limit=None):
    """Copy the output of a command to the log, at most LIMIT bytes plus the end.

    The log belongs to root and a build runs for up to 15 minutes: without a limit
    a customer's script could fill the server's disk. Returns the last bytes.
    """
    limit = limit or LOG_LIMIT
    written, skipped, tail = 0, 0, b""
    while chunk := src.read1(65536):
        head = chunk[:max(limit - written, 0)]
        log.write(head)
        log.flush()
        written += len(head)
        skipped += len(chunk) - len(head)
        tail = (tail + chunk)[-LOG_TAIL:]
    if skipped:
        end = tail[-skipped:]
        if skipped > len(end):
            log.write(b"\n[...]\n")
        log.write(end)
    return tail.decode("utf-8", "replace")


def write_atomic(path, data, mode=0o600):
    fd, tmp = tempfile.mkstemp(dir=os.path.dirname(path))
    try:
        with os.fdopen(fd, "w") as fh:
            fh.write(data)
        os.chmod(tmp, mode)
        os.replace(tmp, path)
    except BaseException:
        with contextlib.suppress(OSError):
            os.unlink(tmp)
        raise


def read(path, default=""):
    try:
        with open(path, encoding="utf-8", errors="replace") as fh:
            return fh.read()
    except OSError:
        return default


def sd_quote(text):
    """Quote one argument for a systemd ExecStart= line."""
    for a, b in (("\\", "\\\\"), ('"', '\\"'), ("%", "%%"), ("$", "$$")):
        text = text.replace(a, b)
    return f'"{text}"'


def parse_env(text):
    """KEY=VALUE lines of a dotenv file, quotes removed."""
    env = {}
    for line in text.splitlines():
        m = re.match(r"\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*?)\s*$", line)
        if not m:
            continue
        value = m.group(2)
        if len(value) > 1 and value[0] == value[-1] == '"':
            value = re.sub(r'\\(["\\])', r"\1", value[1:-1])
        elif len(value) > 1 and value[0] == value[-1] == "'":
            value = value[1:-1]
        else:
            value = re.split(r"\s+#", value)[0]
        env[m.group(1)] = value
    return env


def merge_env(own, base):
    """Dotenv text OWN plus the keys that only BASE (the repository's file) has."""
    have = parse_env(own)
    extra = [line for line in base.splitlines() for key in parse_env(line) if key not in have]
    return (own.rstrip("\n") + "\n" if own.strip() else "") + "".join(line.strip() + "\n" for line in extra)


def set_env(text, **values):
    """Replace or append KEY=VALUE lines."""
    lines = [x for x in text.splitlines() if not re.match(r"\s*(?:export\s+)?(\w+)\s*=", x)
             or re.match(r"\s*(?:export\s+)?(\w+)\s*=", x).group(1) not in values]
    return "\n".join(lines + [f"{k}={v}" for k, v in values.items()]) + "\n"


def env_file_text(env):
    """systemd EnvironmentFile= syntax."""
    out = []
    for key, value in env.items():
        value = value.replace("\\", "\\\\").replace('"', '\\"').replace("\n", " ")
        out.append(f'{key}="{value}"\n')
    return "".join(out)


# ----------------------------------------------------------- validation ----

def check_repo(url):
    """-> (clean https url, embedded token)"""
    url = url.strip()
    m = re.match(r"^(?:https?://)?(?:www\.)?github\.com/([\w.-]+)/([\w.-]+?)(?:\.git)?(?:/tree/.*)?/?$", url)
    if m:
        return f"https://github.com/{m.group(1)}/{m.group(2)}.git", ""
    try:
        parts = urllib.parse.urlsplit(url)
        host, port = parts.hostname or "", parts.port
    except ValueError:
        host, parts, port = "", None, None
    if not parts or parts.scheme != "https" or not re.match(r"^[A-Za-z0-9.-]+\.[A-Za-z]{2,}$", host) \
            or not re.match(r"^/[\w.~/-]+$", parts.path) or parts.query or parts.fragment:
        raise DeployError("Depo adresi geçersiz. Örnek: https://github.com/kullanici/proje")
    token = urllib.parse.unquote(parts.password or parts.username or "")
    netloc = host + (f":{port}" if port else "")
    return f"https://{netloc}{parts.path}", token


def check_public_host(url):
    host = urllib.parse.urlsplit(url).hostname
    try:
        found = {i[4][0] for i in socket.getaddrinfo(host, 443, proto=socket.IPPROTO_TCP)}
    except OSError:
        raise DeployError(f"Depo sunucusu bulunamadı: {host}")
    if not all(ipaddress.ip_address(ip).is_global for ip in found):
        raise DeployError("Depo adresi iç ağa işaret ediyor")


def check_rel(path, label):
    path = path.strip().strip("/")
    if path in ("", "."):
        return ""
    if not re.match(r"^[\w.@/-]{1,200}$", path) or ".." in path.split("/") or path.startswith("-"):
        raise DeployError(f"{label} geçersiz")
    return path


def check_persist(text):
    """Comma separated paths inside the project that outlive a release."""
    paths = sorted({check_rel(x, "Kalıcı klasör") for x in text.split(",")} - {""})
    if len(paths) > 10 or any(p.split("/")[0] in (".git", "node_modules", ".venv") for p in paths) or any(
            b.startswith(a + "/") for a in paths for b in paths):
        raise DeployError("Kalıcı klasör listesi geçersiz")
    return ",".join(paths)


def clean_settings(data):
    text = {k: str(data.get(k) or "").strip() for k in (
        "repo", "branch", "app_type", "root_dir", "install_cmd", "build_cmd", "start_cmd",
        "output_dir", "node_version", "port", "persist")}
    repo, token = check_repo(text["repo"])
    branch = text["branch"] or "main"
    if not re.match(r"^[A-Za-z0-9][\w./-]{0,200}$", branch) or ".." in branch:
        raise DeployError("Dal (branch) adı geçersiz")
    app_type = text["app_type"] or "auto"
    if app_type not in TYPES:
        raise DeployError("Uygulama türü geçersiz")
    for key in ("install_cmd", "build_cmd", "start_cmd"):
        if len(text[key]) > 500 or re.search(r"[\x00-\x1f\x7f]", text[key]):
            raise DeployError("Komut tek satır ve en fazla 500 karakter olmalı")
    if text["node_version"] and text["node_version"] not in NODE_MAJORS:
        raise DeployError("Node sürümü 20, 22 veya 24 olmalı")
    if text["port"] and not (text["port"].isdigit() and 1 <= int(text["port"]) <= 65535):
        raise DeployError("Port geçersiz")
    return {
        "REPO": repo, "BRANCH": branch, "APP_TYPE": app_type,
        "ROOT_DIR": check_rel(text["root_dir"], "Kök klasör"),
        "INSTALL_CMD": text["install_cmd"], "BUILD_CMD": text["build_cmd"], "START_CMD": text["start_cmd"],
        "OUTPUT_DIR": check_rel(text["output_dir"], "Çıktı klasörü"),
        "NODE_VERSION": text["node_version"], "PORT": text["port"], "PERSIST": check_persist(text["persist"]),
    }, token


# ---------------------------------------------------------------- site ----

class Site:
    def __init__(self, user, domain):
        self.user, self.domain = user, domain
        self.home = os.path.join(HOMEDIR, user, "web", domain)
        self.app = os.path.join(self.home, "app")
        self.docroot = os.path.join(self.home, "public_html")
        self.state = os.path.join(HESTIA, "data/users", user, "deploy", domain)
        self.unit = f"hestia-app-{user}-{domain}"
        self.id = hashlib.sha256(f"{user}/{domain}".encode()).hexdigest()[:12]
        self.log_path = os.path.join(self.state, "deploy.log")

    # -- state --
    def init_state(self):
        os.makedirs(self.state, mode=0o700, exist_ok=True)
        os.chmod(os.path.dirname(self.state), 0o700)

    @property
    def conf(self):
        conf = dict.fromkeys(FIELDS, "")
        for line in read(os.path.join(self.state, "deploy.conf")).splitlines():
            m = re.match(r"^([A-Z_]+)='(.*)'$", line)
            if m and m.group(1) in conf:
                conf[m.group(1)] = m.group(2).replace("'\\''", "'")
        return conf

    def save_conf(self, conf):
        quoted = {k: v.replace("'", "'\\''") for k, v in conf.items()}
        write_atomic(os.path.join(self.state, "deploy.conf"),
                     "".join(f"{k}='{quoted[k]}'\n" for k in FIELDS))

    @property
    def status(self):
        base = {"state": "idle", "step": "", "release": "", "commit": "", "message": "", "trigger": "",
                "started": 0, "finished": 0, "type": "", "error": "", "live_release": ""}
        with contextlib.suppress(ValueError):
            base.update(json.loads(read(os.path.join(self.state, "status.json")) or "{}"))
        return base

    def set_status(self, **kw):
        write_atomic(os.path.join(self.state, "status.json"),
                     json.dumps({**self.status, **kw}, ensure_ascii=False))

    def log(self, text):
        with open(self.log_path, "a", encoding="utf-8", errors="replace") as fh:
            fh.write(text.rstrip("\n") + "\n")

    def releases(self):
        meta = {}
        with contextlib.suppress(ValueError):
            meta = json.loads(read(os.path.join(self.state, "releases.json")) or "{}")
        return meta

    def save_releases(self, meta):
        write_atomic(os.path.join(self.state, "releases.json"), json.dumps(meta, ensure_ascii=False))

    # -- running things as the customer --
    def drop(self, cmd):
        return ["setpriv", f"--reuid={self.user}", f"--regid={self.user}", "--init-groups", "--no-new-privs",
                "--"] + cmd

    def as_user(self, cmd, env=None, **kw):
        base = {"PATH": "/usr/local/bin:/usr/bin:/bin", "HOME": os.path.join(self.app, "home"),
                "LANG": "C.UTF-8", "USER": self.user}
        return run(self.drop(cmd), env={**base, **(env or {})}, cwd="/", **kw)

    def user_ok(self, cmd, error, **kw):
        res = self.as_user(cmd, **kw)
        if res.returncode:
            self.log(res.stdout or "")
            raise DeployError(error)
        return res.stdout or ""

    def user_read(self, path):
        res = self.as_user(["head", "-c", str(READ_LIMIT), "--", path], stderr=subprocess.DEVNULL)
        return res.stdout if res.returncode == 0 else ""

    def check_paths(self):
        for path in (self.home, self.docroot, self.app):
            if os.path.lexists(path) and os.path.realpath(path) != os.path.join(
                    os.path.realpath(os.path.join(HOMEDIR, self.user)), "web", os.path.relpath(
                        path, os.path.join(HOMEDIR, self.user, "web"))):
                raise DeployError("Site klasöründe sembolik bağ var; güvenlik nedeniyle durduruldu")

    def prepare_dirs(self):
        self.check_paths()
        pw = pwd.getpwnam(self.user)
        # The domain directory is not writable for the customer, so root adds
        # "app" through a directory handle that cannot be a symlink.
        fd = os.open(self.home, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            with contextlib.suppress(FileExistsError):
                os.mkdir("app", 0o750, dir_fd=fd)
                os.chown("app", pw.pw_uid, pw.pw_gid, dir_fd=fd, follow_symlinks=False)
        finally:
            os.close(fd)
        self.check_paths()
        self.user_ok(["mkdir", "-p", f"{self.app}/releases", f"{self.app}/home"], "Sürüm klasörü açılamadı")

    # -- panel --
    def panel(self, *cmd, check=True):
        res = run([os.path.join(BIN, cmd[0]), *cmd[1:]])
        if check and res.returncode:
            self.log(res.stdout)
            raise DeployError(f"Panel işlemi başarısız: {cmd[0]}")
        return res

    def web(self, key):
        for line in read(os.path.join(HESTIA, "data/users", self.user, "web.conf")).splitlines():
            if line.startswith(f"DOMAIN='{self.domain}' "):
                m = re.search(rf"(?:^| ){key}='([^']*)'", line)
                return m.group(1) if m else ""
        return ""

    def set_web(self, **values):
        script = ('source /etc/hestiacp/hestia.conf; source "$HESTIA/func/main.sh"; user=$1; domain=$2; shift 2; '
                  'USER_DATA="$HESTIA/data/users/$user"; while [ $# -gt 0 ]; do '
                  'add_object_key web DOMAIN "$domain" "$1" TIME; '
                  'update_object_value web DOMAIN "$domain" "\\$$1" "$2"; shift 2; done')
        args = [x for pair in values.items() for x in pair]
        if run(["bash", "-c", script, "_", self.user, self.domain, *args]).returncode:
            raise DeployError("Domain ayarı yazılamadı")

    @property
    def proxied(self):
        """nginx in front of Apache (True) or nginx alone (False)."""
        conf = read(os.path.join(HESTIA, "conf/hestia.conf"))
        m = re.search(r"^PROXY_SYSTEM='([^']+)'", conf, re.M)
        return bool(m and m.group(1) != "no")

    def server(self):
        m = re.search(r"^WEB_SYSTEM='(\w+)'", read(os.path.join(HESTIA, "conf/hestia.conf")), re.M)
        return m.group(1) if m and self.proxied else "apache2"

    def set_public(self, name):
        """Serve public_html/NAME. Only a document root set here is ever reset."""
        mark = os.path.join(self.state, "docroot")
        now = self.web("CUSTOM_DOCROOT").rstrip("/")
        if name:
            if now != os.path.join(self.docroot, name):
                self.panel("v-change-web-domain-docroot", self.user, self.domain, self.domain, name, "yes", "no")
            write_atomic(mark, name)
        elif os.path.exists(mark):
            if now:
                self.panel("v-change-web-domain-docroot", self.user, self.domain, "default", "", "", "no")
            os.unlink(mark)

    def extra_conf(self, server, text):
        """Root-owned snippet that the domain's vhost includes; empty TEXT removes it."""
        base = os.path.join(HOMEDIR, self.user, "conf/web", self.domain)
        for name in (f"{server}.conf_deploy", f"{server}.ssl.conf_deploy"):
            path = os.path.join(base, name)
            if text:
                write_atomic(path, text, 0o644)
            elif os.path.exists(path):
                os.unlink(path)

    def set_vhost(self, template, port=None, public="", static=()):
        """Point nginx to TEMPLATE/port. The port is stored first: the template
        falls back to port 9 (permanent 502) when it is missing."""
        if port is not None:
            self.set_web(APP_BACKEND_PORT=str(port))
        self.set_public(public)
        self.extra_conf("nginx", "".join(
            f"location ^~ {url} {{\n\troot {self.docroot};\n\ttry_files $uri =404;\n"
            "\tdisable_symlinks if_not_owner;\n\texpires 1h;\n}\n" for url in static))
        before = nginx_workers()
        if self.proxied:
            if template == "default":  # PHP is served by the web server behind it
                self.panel("v-change-web-domain-tpl", self.user, self.domain, template, "yes")
            self.panel("v-change-web-domain-proxy-tpl", self.user, self.domain, template,
                       self.web("PROXY_EXT"), "yes")
        else:
            self.panel("v-change-web-domain-tpl", self.user, self.domain, template, "yes")
        for _ in range(20):
            if nginx_workers() - before:
                break
            time.sleep(0.25)
        else:  # "nginx -t" does not see e.g. a port that is already in use
            raise DeployError("Web sunucusu yeni ayarı yükleyemedi; lütfen destek ile iletişime geçin")
        time.sleep(1)  # old nginx workers finish; nothing may still use the previous port


# ---------------------------------------------------------------- ports ----

def nginx_workers():
    master = read("/run/nginx.pid").strip()
    return set(run(["pgrep", "-P", master]).stdout.split()) if master.isdigit() else set()


def ports_of_others(site):
    """Ports that belong to any other domain, Docker app or deploy in progress."""
    used = set()
    own_conf = os.path.join(HESTIA, "data/users", site.user, "web.conf")
    for path in glob_users("web.conf"):
        for line in read(path).splitlines():
            if path != own_conf or not line.startswith(f"DOMAIN='{site.domain}' "):
                used |= set(re.findall(r"APP_BACKEND_PORT='(\d+)'", line))
    apps = os.path.join(HESTIA, "data/docker-apps")
    for name in os.listdir(apps) if os.path.isdir(apps) else []:
        used |= set(re.findall(r":(\d+)(?=[ '])", read(os.path.join(apps, name, "app.conf"))))
    # "port" is written before the permanent service runs or web.conf knows it:
    # without it two deploys at the same time could share one port.
    for path in glob_users("deploy/*/docker/port") + glob_users("deploy/*/port"):
        if not path.startswith(site.state + "/"):
            used.add(read(path).strip())
    return used


def alloc_port(site, extra=()):
    """Reserve nothing, just find a free one; callers hold PORT_LOCK."""
    used = ports_of_others(site) | {str(p) for p in extra}
    listening = set(re.findall(r":(\d+)\s", run(["ss", "-Hltn"]).stdout))
    for port in range(9100, 10000):
        if str(port) not in used | listening:
            return port
    raise DeployError("Sunucuda boş uygulama portu kalmadı")


def glob_users(pattern):
    import glob
    return glob.glob(os.path.join(HESTIA, "data/users/*", pattern))


@contextlib.contextmanager
def flock(path):
    with open(path, "w") as fh:
        fcntl.flock(fh, fcntl.LOCK_EX)
        yield fh


@contextlib.contextmanager
def build_slot(user):
    """At most DEPLOY_CONCURRENCY (default 2) builds on the whole server and
    DEPLOY_PER_USER (default 1) per customer, so nobody can block the others."""
    def slots(name, key, default):
        m = re.search(rf"^{key}='(\d+)'", conf, re.M)
        return [f"/run/lock/nexvia-build-{name}{i}.lock" for i in range(max(1, int(m.group(1)) if m else default))]

    conf = read(os.path.join(HESTIA, "conf/hestia.conf"))
    with any_lock(slots(f"user-{user}-", "DEPLOY_PER_USER", 1)), any_lock(slots("", "DEPLOY_CONCURRENCY", 2)):
        yield


@contextlib.contextmanager
def any_lock(paths):
    """Wait until one of PATHS can be locked."""
    files = [open(path, "w") for path in paths]
    try:
        while True:
            for fh in files:
                try:
                    fcntl.flock(fh, fcntl.LOCK_EX | fcntl.LOCK_NB)
                except BlockingIOError:
                    continue
                yield
                return
            time.sleep(2)
    finally:
        for fh in files:
            fh.close()


# --------------------------------------------------------------- deploy ----

def healthy(port, host, timeout=60, alive=lambda: True):
    """True as soon as the port answers HTTP with a status below 500."""
    last = "bağlantı kurulamadı"
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        if not alive():
            return False, "uygulama başladıktan hemen sonra kapandı"
        try:
            with contextlib.closing(http.client.HTTPConnection("127.0.0.1", port, timeout=10)) as conn:
                conn.request("GET", "/", headers={"Host": host, "X-Forwarded-Proto": "https",
                                                  "User-Agent": "NexviaCP-HealthCheck"})
                code = conn.getresponse().status
            if code < 500:
                return True, ""
            last = f"ana sayfa HTTP {code} döndü"
        except (OSError, http.client.HTTPException):
            pass
        time.sleep(1)
    return False, last


# Nuxt, Astro, SvelteKit and NestJS build output
SERVER_ENTRIES = (".output/server/index.mjs", "dist/server/entry.mjs", "build/index.js", "dist/main.js")
DEV_SERVER = re.compile(r"^(vite|react-scripts|vue-cli-service|ng|astro|nuxt|webpack|parcel|gatsby|live-server)\b")


class Deploy:
    def __init__(self, site, release, trigger):
        self.site, self.release, self.trigger = site, release, trigger
        self.conf = site.conf
        self.dir = os.path.join(site.app, "releases", release)
        self.work = os.path.join(self.dir, self.conf["ROOT_DIR"]) if self.conf["ROOT_DIR"] else self.dir
        self.env = {}
        self.type = ""
        self.static = []  # URL paths that nginx serves from public_html (Django)
        self.path = "/usr/local/bin:/usr/bin:/bin"

    def step(self, name, text):
        self.site.set_status(step=name)
        self.site.log(f"\n==> {text}")

    def has(self, *names, base=None):
        """First of NAMES that is a regular file in the release (looked up as the customer)."""
        for name in names:
            if self.site.as_user(["test", "-f", os.path.join(base or self.work, name)]).returncode == 0:
                return name
        return ""

    # -- build commands --
    def build(self, command, cwd=None, error="Komut başarısız oldu", label=""):
        """Run COMMAND as the customer with hard resource limits, output to the log."""
        self.site.log(f"$ {label or command}")
        env_path = os.path.join(self.site.state, "build.env")
        write_atomic(env_path, env_file_text({
            **{k: v for k, v in self.env.items() if k not in RESERVED_ENV},
            "PATH": self.path, "HOME": os.path.join(self.site.app, "home"), "LANG": "C.UTF-8", "CI": "1",
            "COREPACK_ENABLE_DOWNLOAD_PROMPT": "0", "NEXT_TELEMETRY_DISABLED": "1"}))
        with open(self.site.log_path, "ab") as log:
            proc = subprocess.Popen([
                "systemd-run", "--quiet", "--wait", "--pipe", "--collect", f"--unit=nexvia-build-{self.site.id}",
                f"--property=User={self.site.user}", f"--property=Group={self.site.user}",
                f"--property=WorkingDirectory={cwd or self.work}", f"--property=EnvironmentFile={env_path}",
                "--property=MemoryMax=2G", "--property=MemorySwapMax=0", "--property=CPUQuota=200%",
                "--property=TasksMax=512", f"--property=RuntimeMaxSec={BUILD_TIMEOUT}",
                "--property=NoNewPrivileges=yes", "--property=PrivateTmp=yes", "--property=ProtectSystem=full",
                "--", "/bin/bash", "-c", command], stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                stderr=subprocess.STDOUT)
            tail = copy_output(proc.stdout, log)[-6000:]
        code = proc.wait()
        if code:
            if re.search(r"ENOSPC|EDQUOT|[Dd]isk quota exceeded|No space left", tail):
                error = "Disk kotası doldu"
            elif re.search(r"heap out of memory|\bKilled\b", tail) or code == 137:
                error = "Derleme bellek sınırını (2 GB) aştı"
            raise DeployError(f"{error} (çıkış kodu {code})")

    # -- steps --
    def clone(self):
        site, conf = self.site, self.conf
        self.step("clone", f"Depo indiriliyor: {conf['REPO']} ({conf['BRANCH']})")
        check_public_host(conf["REPO"])
        env = {"GIT_TERMINAL_PROMPT": "0", "GIT_CONFIG_NOSYSTEM": "1", "GIT_CONFIG_GLOBAL": "/dev/null",
               "GIT_LFS_SKIP_SMUDGE": "1"}
        token = read(os.path.join(site.state, "token")).strip()
        cmd = ["git", "-c", "protocol.allow=never", "-c", "protocol.https.allow=always",
               "-c", "credential.helper="]
        if token:
            # Expanded by git's own shell from the environment: not in argv, not on disk.
            # Bound to the repository host, so submodules elsewhere never get the token.
            host = "https://" + urllib.parse.urlsplit(conf["REPO"]).netloc
            env["NEXVIA_GIT_TOKEN"] = token
            cmd += ["-c", f"credential.{host}.helper=!f() {{ echo username=x-access-token; "
                          "echo \"password=$NEXVIA_GIT_TOKEN\"; }; f"]
        cmd += ["clone", "--quiet", "--depth", "1", "--recurse-submodules", "--shallow-submodules",
                "--branch", conf["BRANCH"], "--", conf["REPO"], self.dir]
        try:
            res = site.as_user(cmd, env=env, timeout=300)
        except subprocess.TimeoutExpired:
            raise DeployError("Depo 5 dakikada indirilemedi")
        if res.returncode:
            out = res.stdout or ""
            site.log(out.replace(token, "***") if token else out)
            if "Remote branch" in out:
                raise DeployError(f"'{conf['BRANCH']}' dalı depoda bulunamadı")
            if re.search(r"Authentication failed|could not read Username|not found|403|401", out):
                raise DeployError("Depoya erişilemedi. Depo özelse erişim jetonu (token) ekleyin")
            if re.search(r"quota|No space left", out):
                raise DeployError("Disk kotası doldu")
            raise DeployError("Depo indirilemedi")
        info = site.as_user(["git", "-C", self.dir, "log", "-1", "--format=%h%n%s"]).stdout.split("\n")
        site.set_status(commit=info[0][:40], message=(info[1] if len(info) > 1 else "")[:200])
        if self.conf["ROOT_DIR"]:
            real = site.as_user(["realpath", "-e", "--", self.work]).stdout.strip()
            if real != os.path.realpath(self.dir) + "/" + self.conf["ROOT_DIR"]:
                raise DeployError(f"Kök klasör bulunamadı: {self.conf['ROOT_DIR']}")
        # One source for settings: public_html/.env (panel page, file manager).
        # Keys that only the repository's own .env has are added to it.
        own = site.user_read(os.path.join(site.docroot, ".env"))
        self.repo_env = site.user_read(os.path.join(self.work, ".env"))
        self.write_env(merge_env(own, self.repo_env))

    def write_env(self, text, live=False):
        """Settings of this release; with LIVE also the customer's public_html/.env."""
        self.dotenv, self.env = text, parse_env(text)
        for folder in [self.work] + ([self.site.docroot] if live else []):
            if text:
                self.site.user_ok(["bash", "-c", 'umask 077; cat > "$1"', "_", os.path.join(folder, ".env")],
                                  ".env yazılamadı", input=text)

    def detect(self):
        kind = self.conf["APP_TYPE"]
        docker = self.has("Dockerfile", "compose.yaml", "compose.yml", "docker-compose.yaml", "docker-compose.yml")
        customer_docker = bool(re.search(r"^CUSTOMER_DOCKER='yes'", read(
            os.path.join(HESTIA, "conf/hestia.conf")), re.M))
        self.scan, parts = {}, []
        scan = self.site.as_user(["python3", "-I", os.path.join(HESTIA, "lib/nexvia-repo-scan.py"), self.work],
                                 stderr=subprocess.DEVNULL, timeout=120)
        with contextlib.suppress(ValueError):
            data = json.loads(scan.stdout)
            parts = [c for c in data.get("components") or [] if isinstance(c, dict)]
            self.scan = next((c for c in parts if c.get("path") == "."), {})
        if kind == "auto":
            if docker and customer_docker:
                kind = "docker"
            else:
                mode = self.scan.get("mode", "")
                kind = {"react": "static", "next": "node"}.get(mode, mode)
                if mode == "react" and self.start_script():
                    kind = "node"  # an API server that also serves the React build
                if kind not in TYPES or kind == "php" and not self.has("index.php", "public/index.php",
                                                                       "composer.json", "artisan"):
                    kind = "static" if self.has("index.html") else ""
            if not kind and self.site.as_user(["bash", "-c", 'find "$1" -maxdepth 4 -name "*.csproj" -exec grep -lE '
                                               '"Microsoft.NET.Sdk.(Web|BlazorWebAssembly)" {} + | grep -q .',
                                               "_", self.work]).returncode == 0:
                kind = "dotnet"  # a solution with its projects in folders
            if not kind:
                other = self.has(*DOCKER_ONLY)
                if other and not docker:
                    raise DeployError(f"{DOCKER_ONLY[other]} projesi algılandı; yayınlamak için depoya Dockerfile "
                                      "ekleyin" + ("" if customer_docker else " (Docker bu sunucuda müşterilere kapalı)"))
                folders = [str(c.get("path")) for c in parts if c.get("path") not in (None, ".")]
                raise DeployError(
                    "Docker projesi algılandı ama Docker bu sunucuda müşterilere kapalı" if docker
                    else "Uygulama türü algılanamadı; ayarlardan tür ve kök klasör seçin"
                    + (f" (bulunan klasörler: {', '.join(folders[:6])})" if folders else ""))
        self.type = kind
        self.site.set_status(type=kind)
        self.site.log(f"Uygulama türü: {kind}" + (f" ({self.scan['tech']})" if self.scan.get("tech") else ""))

    # -- node --
    def node_setup(self):
        major = self.conf["NODE_VERSION"]
        if not major:
            wanted = str(self.scan.get("runtime_version") or "")
            numbers = [int(n) for n in re.findall(r"(?<![\d.])(\d{2})(?=\D|$)", wanted)]
            major = "22"
            if numbers:
                if ">" in wanted or "^" not in wanted and "lts" in wanted:
                    major = "22" if numbers[0] <= 22 else "24"
                else:
                    major = str(min((int(m) for m in NODE_MAJORS if int(m) >= max(numbers)), default=24))
        self.site.log(f"Node.js {major}")
        if not os.path.exists(f"{NODE_DIR}/{major}/bin/node"):
            res = run([os.path.join(BIN, "v-add-sys-node"), major])
            if res.returncode:
                self.site.log(res.stdout)
                raise DeployError(f"Node.js {major} kurulamadı")
        self.path = f"{NODE_DIR}/{major}/bin:{self.path}"

    def package(self):
        try:
            data = json.loads(self.site.user_read(os.path.join(self.work, "package.json")) or "{}")
        except ValueError:
            raise DeployError("package.json okunamadı (geçersiz JSON)")
        return data if isinstance(data, dict) else {}

    def node_build(self):
        site = self.site
        self.node_setup()
        self.pm = "npm"
        base = self.work
        if self.has("package.json"):
            locks = {"pnpm-lock.yaml": "pnpm", "yarn.lock": "yarn", "bun.lock": "bun", "bun.lockb": "bun",
                     "package-lock.json": "npm"}
            lock = self.has(*locks)
            if not lock and self.work != self.dir and self.has("package.json", base=self.dir):
                lock, base = self.has(*locks, base=self.dir), self.dir  # monorepo workspace
            self.pm = locks.get(lock, "npm")
            if self.pm == "bun" and not shutil.which("bun"):
                self.pm, lock = "npm", ""
            berry = self.pm == "yarn" and self.has(".yarnrc.yml", base=base)
            install = self.conf["INSTALL_CMD"] or {
                "npm": "npm ci --include=dev --no-audit --no-fund" if lock
                else "npm install --include=dev --no-audit --no-fund",
                "pnpm": "corepack pnpm install --frozen-lockfile --prod=false",
                "yarn": "corepack yarn install --immutable" if berry
                else "corepack yarn install --frozen-lockfile --production=false",
                "bun": "bun install --frozen-lockfile"}[self.pm]
            self.step("install", "Bağımlılıklar kuruluyor")
            self.build(install, cwd=self.work if self.conf["INSTALL_CMD"] else base,
                       error="Bağımlılıklar kurulamadı")
            runner = {"npm": "npm run", "pnpm": "corepack pnpm run", "yarn": "corepack yarn run",
                      "bun": "bun run"}[self.pm]
            self.runner = runner
            pkg = self.package()
            if self.has("prisma/schema.prisma"):
                self.build("npx --no-install prisma generate", error="Prisma istemcisi üretilemedi")
            command = self.conf["BUILD_CMD"] or (f"{runner} build" if (pkg.get("scripts") or {}).get("build") else "")
        else:
            self.runner, command = "npm run", self.conf["BUILD_CMD"]
        if command:
            self.step("build", "Proje derleniyor")
            self.build(command, error="Derleme başarısız oldu")
        site.check_paths()

    def start_script(self):
        """Name of the package.json script that starts a real server."""
        scripts = self.package().get("scripts") or {}
        for name in ("start:prod", "start"):
            if isinstance(scripts.get(name), str) and not DEV_SERVER.match(scripts[name].strip()):
                return name
        return ""

    def node_is_static(self):
        """After the build: only files came out and nothing would serve them."""
        if self.conf["APP_TYPE"] != "auto" or self.conf["START_CMD"]:
            return False
        if self.has("out/index.html") and "next" in (self.package().get("dependencies") or {}):
            return True  # Next.js "output: export"; next start refuses to run
        if self.start_script() or self.has(*SERVER_ENTRIES):
            return False
        try:
            return bool(self.static_output())
        except DeployError:
            return False

    def node_start(self):
        if self.conf["START_CMD"]:
            return self.conf["START_CMD"]
        script = self.start_script()
        if script:
            return f"{self.runner} {script}"
        pkg = self.package()
        if "next" in (pkg.get("dependencies") or {}):
            return "npx --no-install next start"
        entry = self.has(*SERVER_ENTRIES, "dist/index.js", "dist/server.js", "server.js", "index.js", "app.js",
                         "main.js")
        main = str(pkg.get("main") or "")
        if not entry and re.match(r"^[\w./-]+$", main):
            entry = self.has(main)
        if not entry:
            raise DeployError("Başlatma komutu bulunamadı; package.json içine 'start' ekleyin veya ayarlardan girin")
        return f"node {entry}"

    # -- static --
    def static_output(self):
        if self.conf["OUTPUT_DIR"]:
            names = [self.conf["OUTPUT_DIR"]]
        elif self.has("package.json"):
            names = [str(self.scan.get("output_dir") or "dist"), "dist", "out", ".output/public", "build", "_site",
                     "public"]
        else:
            names = ["."]
        for name in names:
            path = self.site.as_user(["realpath", "-e", "--", os.path.join(self.work, name)]).stdout.strip()
            if not (path + "/").startswith(os.path.realpath(self.dir) + "/"):
                continue
            if self.has("index.html", base=path):
                return path
            # Angular: dist/<project>/browser/index.html
            found = self.site.as_user(["find", path, "-maxdepth", "3", "-name", "index.html",
                                       "-not", "-path", "*/node_modules/*", "-print", "-quit"]).stdout.strip()
            if found and name != ".":
                return os.path.dirname(found)
        raise DeployError("Derleme çıktısında index.html bulunamadı; çıktı klasörünü ayarlardan belirtin")

    def sync(self, src, delete):
        cmd = ["rsync", "-a", "--delay-updates", "--chmod=D755,F644", "--exclude=/.env", "--exclude=.git",
               "--exclude=/.well-known", "--exclude=/deploy.php"]
        if delete:
            cmd += ["--delete-after", "--exclude=/node_modules"]
        else:
            cmd += ["--exclude=*.sqlite", "--exclude=*.sqlite3"]
            if self.has("bin/console"):  # Symfony's cache holds the absolute path of the release
                cmd += ["--exclude=/var/cache"]
        self.site.user_ok(cmd + [src + "/", self.site.docroot + "/"], "Dosyalar yayına kopyalanamadı")
        if not delete:
            # A live SQLite database is never replaced; one from the repository only seeds it.
            self.site.user_ok(["rsync", "-r", "--chmod=D755,F644", "--ignore-existing", "--prune-empty-dirs", "--exclude=/node_modules",
                               "--exclude=.git", "--include=*/", "--include=*.sqlite", "--include=*.sqlite3",
                               "--exclude=*", src + "/", self.site.docroot + "/"], "Dosyalar yayına kopyalanamadı")
        self.site.as_user(["bash", "-c", '[ ! -f "$1/.env" ] || chmod 600 "$1/.env"', "_", self.site.docroot])

    def publish_static(self):
        src = self.static_output()
        # A rollback has no scan result: remember the folder that was found
        self.output = os.path.relpath(src, os.path.realpath(self.work))
        self.stop_backends()
        self.sync(src, delete=True)
        # Without a 404 page of its own the site is treated as a single page app.
        self.site.set_vhost("static-site" if self.has("404.html", base=src) else "static-spa", "")

    # -- php --
    def php_build(self):
        m = re.search(r"PHP-(\d)_(\d)", self.site.web("BACKEND"))
        php = f"/usr/bin/php{m.group(1)}.{m.group(2)}" if m else "/usr/bin/php"
        self.php = php if os.path.exists(php) else "/usr/bin/php"
        artisan = self.has("artisan")
        if artisan:
            self.laravel_env()
        elif self.repo_env:  # e.g. Symfony reads its defaults from .env
            self.write_env(self.dotenv, live=True)
        # "${OTHER}" references are for the framework, not for systemd.
        self.env = {k: v for k, v in self.env.items() if "${" not in v}
        if self.has("composer.json"):
            self.step("install", "Composer paketleri kuruluyor")
            composer = shutil.which("composer")
            if not composer:
                self.site.panel("v-add-user-composer", self.site.user)
                composer = os.path.join(HOMEDIR, self.site.user, ".composer/composer")
            self.build(self.conf["INSTALL_CMD"] or f"{self.php} {composer} install --no-dev --no-interaction "
                       "--prefer-dist --optimize-autoloader", error="Composer paketleri kurulamadı")
        if self.has("package.json"):
            self.node_build()
        elif self.conf["BUILD_CMD"]:
            self.step("build", "Proje derleniyor")
            self.build(self.conf["BUILD_CMD"], error="Derleme başarısız oldu")
        if artisan:
            if not self.env.get("APP_KEY"):
                key = self.site.user_ok([self.php, os.path.join(self.work, "artisan"), "key:generate", "--show",
                                         "--no-ansi"], "Laravel anahtarı üretilemedi", stderr=subprocess.DEVNULL)
                self.write_env(set_env(self.dotenv, APP_KEY=key.strip()), live=True)
                self.env = {k: v for k, v in self.env.items() if "${" not in v}
            if self.env.get("DB_DATABASE") or self.env.get("DATABASE_URL"):
                self.build(f"{self.php} artisan migrate --force --no-interaction",
                           error="Veritabanı güncellenemedi (migrate). Panelden veritabanı oluşturup "
                                 "DB_* bilgilerini ortam değişkenlerine yazın")

    def laravel_env(self):
        """A project that was never configured starts from .env.example, in production mode."""
        text = self.dotenv
        if not self.env.get("APP_KEY"):
            text = merge_env(text, self.site.user_read(os.path.join(self.work, ".env.example")))
            own = parse_env(self.dotenv)
            scheme = "https" if self.site.web("SSL") == "yes" else "http"
            text = set_env(text, **{k: v for k, v in {
                "APP_ENV": "production", "APP_DEBUG": "false",
                "APP_URL": f"{scheme}://{self.site.domain}"}.items() if k not in own})
        env = parse_env(text)
        if env.get("DB_CONNECTION") == "sqlite" and not env.get("DB_DATABASE"):
            path = f"{self.site.docroot}/database/database.sqlite"
            self.site.user_ok(["bash", "-c", 'mkdir -p "${1%/*}" && touch "$1"', "_", path],
                              "SQLite dosyası oluşturulamadı")
            text = set_env(text, DB_DATABASE=path)
        self.write_env(text, live=True)

    def publish_php(self):
        site = self.site
        self.stop_backends()
        live = site.status["live_release"]
        old = site.releases().get(live, {}).get("files", [])
        new = site.as_user(["git", "-C", self.work, "ls-files", "-z"]).stdout.split("\0")
        self.files = [f for f in new if f]
        self.sync(self.work, delete=False)
        if self.has("bin/console"):
            site.as_user(["rm", "-rf", "--", f"{site.docroot}/var/cache"])
        # Files removed from the repository go; uploads and caches stay.
        gone = [f for f in set(old) - set(self.files) if f not in (".env", "deploy.php")]
        if gone:
            site.as_user(["xargs", "-0", "rm", "-f", "--"], input="\0".join(
                os.path.join(site.docroot, f) for f in gone))
        if not self.has("index.html"):
            site.as_user(["bash", "-c", 'grep -q "<title>Coming Soon</title>" "$1" 2>/dev/null && rm -f -- "$1"',
                          "_", f"{site.docroot}/index.html"])
        public = "" if self.has("index.php") else next(
            (d for d in PUBLIC_DIRS if self.has(f"{d}/index.php")), "")
        fallback = site.proxied and public and not self.has(".htaccess", f"{public}/.htaccess")
        site.extra_conf(site.server(), f"<Directory {site.docroot}/{public}>\n    FallbackResource /index.php\n"
                        "</Directory>\n" if fallback else "")
        if self.has("artisan") and not site.proxied:
            site.set_vhost("laravel", "")  # its root is public/
        elif self.has("wp-includes/version.php") and not site.proxied:
            site.set_vhost("wordpress", "")
        else:
            site.set_vhost("default", "", public)
        if self.has("artisan"):
            php = getattr(self, "php", "/usr/bin/php")
            for args in (["storage:link"], ["config:clear"], ["route:clear"], ["view:clear"], ["queue:restart"]):
                site.as_user([php, f"{site.docroot}/artisan", *args, "--no-interaction"], timeout=60)

    # -- python / dotnet --
    def python_build(self):
        self.step("install", "Python paketleri kuruluyor")
        self.build("python3 -m venv .venv", error="Python sanal ortamı oluşturulamadı")
        self.path = f"{self.work}/.venv/bin:{self.path}"
        command = self.conf["INSTALL_CMD"]
        if not command and self.has("requirements.txt"):
            command = "pip install --no-cache-dir -r requirements.txt"
        elif not command and self.has("pyproject.toml"):
            command = "pip install --no-cache-dir ."
        if command:
            self.build(command, error="Python paketleri kurulamadı")
        if not self.conf["START_CMD"]:
            self.build("pip install --no-cache-dir gunicorn", error="gunicorn kurulamadı")
        if self.conf["BUILD_CMD"]:
            self.step("build", "Proje derleniyor")
            self.build(self.conf["BUILD_CMD"], error="Derleme başarısız oldu")
        self.django = bool(self.has("manage.py") and self.has("bin/django-admin", base=f"{self.work}/.venv"))
        self.persist(["db.sqlite3"] if self.django else [])
        if self.django:
            self.django_setup()

    def django_setup(self):
        """Check the settings, apply migrations, publish static files for nginx."""
        site = self.site
        self.step("build", "Django hazırlanıyor")
        code = ("import json,os\nfrom django.conf import settings as s\nfrom django.http.request import validate_host\n"
                "from django.core.management import call_command\n"
                "d=os.environ['NEXVIA_DOMAIN']; w=os.environ['NEXVIA_DOCROOT']\n"
                "ok=validate_host(d,s.ALLOWED_HOSTS); u=s.STATIC_URL or ''; r=str(s.STATIC_ROOT or '')\n"
                "if 'django.contrib.staticfiles' in s.INSTALLED_APPS and u.startswith('/') and u.strip('/'):\n"
                "    if not r: r=s.STATIC_ROOT=os.path.join(w,u.strip('/'))\n"
                "    call_command('collectstatic',interactive=False,verbosity=0)\n"
                "else: r=''\n"
                "print('NEXVIA'+json.dumps({'host':ok,'static':u if r else '','root':r,'media':s.MEDIA_URL,"
                "'media_root':str(s.MEDIA_ROOT or ''),'debug':s.DEBUG}))\n")
        self.env.update(NEXVIA_DOMAIN=site.domain, NEXVIA_DOCROOT=site.docroot)
        self.build(f"python manage.py shell -c {shlex.quote(code)}", error="Django ayarları yüklenemedi",
                   label="python manage.py collectstatic --noinput")
        found = re.findall(r"^NEXVIA(\{.*\})$", read(site.log_path), re.M)
        info = json.loads(found[-1]) if found else {}
        info.update({k: str(info.get(k) or "") for k in ("static", "root", "media", "media_root")})
        if not info.get("host"):
            raise DeployError(f"Django ALLOWED_HOSTS ayarında {site.domain} yok; settings.py içine ekleyin")
        if info.get("debug"):
            site.log("UYARI: Django DEBUG=True ile çalışıyor; canlıda False olmalı")
        for url, root, keep in ((info["static"], info["root"], False), (info["media"], info["media_root"], True)):
            url = "/" + str(url).strip("/") + "/"
            if not root or not re.match(r"^/[\w-]+(/[\w-]+)*/$", url):
                continue
            target = site.docroot + url.rstrip("/")
            rel = os.path.relpath(root, self.work)
            if keep and not rel.startswith(".."):  # uploads live in public_html, outside the releases
                self.link(check_rel(rel, "MEDIA_ROOT"), target)
            elif not keep and os.path.normpath(root) != target:
                site.user_ok(["bash", "-c", 'mkdir -p "$2" && rsync -a --chmod=D755,F644 "$1/" "$2/"', "_",
                              root, target], "Statik dosyalar kopyalanamadı")
            elif keep:
                continue
            self.static.append(url)
        self.build("python manage.py migrate --noinput", error="Veritabanı güncellenemedi (migrate). "
                   "Veritabanı bilgilerini ortam değişkenlerinden kontrol edin")

    # -- data that outlives a release --
    def persist(self, defaults=(), base=None):
        for rel in filter(None, self.conf["PERSIST"].split(",") + [
                d for d in defaults if d not in self.conf["PERSIST"].split(",")]):
            self.link(rel, f"{self.site.app}/shared/{rel}", base)

    def link(self, rel, target, base=None):
        """Replace REL in the release with a symlink to TARGET. The first
        release seeds the target; later ones never overwrite it."""
        self.site.user_ok(["bash", "-c", """set -e
src=$1; dst=$2; name=${dst##*/}
mkdir -p "${dst%/*}" "${src%/*}"
if [ ! -e "$dst" ]; then
  if [ -e "$src" ]; then cp -a -- "$src" "$dst"
  elif [[ "$name" != *.* ]]; then mkdir -p "$dst"; fi
fi
rm -rf -- "$src"; ln -s -- "$dst" "$src" """, "_", os.path.join(base or self.work, rel), target],
                          f"Kalıcı klasör bağlanamadı: {rel}")

    def python_start(self):
        if self.conf["START_CMD"]:
            return self.conf["START_CMD"]
        if self.has("manage.py"):
            m = re.search(r"DJANGO_SETTINGS_MODULE['\"]\s*,\s*['\"]([\w.]+)\.settings",
                          self.site.user_read(os.path.join(self.work, "manage.py")))
            if m:
                return f"gunicorn --bind 127.0.0.1:$PORT {m.group(1)}.wsgi:application"
        entry = self.has("main.py", "app.py", "server.py", "wsgi.py")
        source = self.site.user_read(os.path.join(self.work, entry)) if entry else ""
        m = re.search(r"^(\w+)\s*(?::\s*\w+\s*)?=\s*(FastAPI|Starlette|Flask)\(", source, re.M)
        if m and m.group(2) != "Flask":
            return f"uvicorn --host 127.0.0.1 --port $PORT {entry[:-3]}:{m.group(1)}"
        if m:
            return f"gunicorn --bind 127.0.0.1:$PORT {entry[:-3]}:{m.group(1)}"
        raise DeployError("Python başlatma komutu bulunamadı; ayarlardan girin")

    def dotnet_build(self):
        if not shutil.which("dotnet"):
            raise DeployError(".NET SDK sunucuda kurulu değil; projeye Dockerfile ekleyebilirsiniz")
        self.step("build", ".NET projesi derleniyor")
        projects = self.site.as_user(["bash", "-c", 'cd "$1" && grep -rlE --include="*.csproj" --include="*.fsproj" '
                                      '"Microsoft.NET.Sdk.(Web|BlazorWebAssembly)" . | '
                                      'while read -r f; do echo "$(tr -cd / <<< "$f" | wc -c) $(grep -c Sdk.Web '
                                      '"$f") $f"; done | sort -k1,1n -k3 ', "_", self.work]).stdout.splitlines()
        rows = [x.split(" ", 2) for x in projects if not re.search(r"[Tt]ests?\.[cf]sproj$", x)]
        web = [x[2] for x in rows if x[1] != "0"]
        wasm = [x[2] for x in rows if x[1] == "0"]
        found = (web or wasm or [""])[0]
        if not found and not self.conf["BUILD_CMD"]:
            raise DeployError("Web projesi (.csproj) bulunamadı")
        if len(web) > 1:
            self.site.log(f"Birden çok web projesi var; {found} yayınlanıyor (kök klasör ayarıyla değiştirebilirsiniz)")
        try:
            self.build(self.conf["BUILD_CMD"] or f"dotnet publish {shlex.quote(found)} -c Release -o .nexvia-out",
                       error="Derleme başarısız oldu")
        except DeployError:
            if "NETSDK1045" in read(self.site.log_path)[-8000:]:
                raise DeployError("Proje, sunucudaki .NET SDK'dan daha yeni bir sürüm istiyor; "
                                  "TargetFramework değerini düşürün veya Dockerfile ekleyin")
            raise
        if not web and wasm and self.has(".nexvia-out/wwwroot/index.html"):
            self.type = "static"  # Blazor WebAssembly runs in the browser
            self.site.set_status(type="static")
            self.conf["OUTPUT_DIR"] = ".nexvia-out/wwwroot"
            return self.publish_static()
        # The assembly may have another name than the project file.
        names = self.site.as_user(["find", f"{self.work}/.nexvia-out", "-maxdepth", "1", "-name",
                                   "*.runtimeconfig.json", "-printf", "%f\\n"]).stdout.split("\n")
        names = [n[:-len(".runtimeconfig.json")] for n in names if n]
        name = os.path.basename(found)[:-7]
        self.dotnet_dll = (name if name in names or not names else names[0]) + ".dll"
        self.persist(base=f"{self.work}/.nexvia-out" if names else None)

    def dotnet_start(self):
        # Content root = working directory, so wwwroot and appsettings are found.
        return self.conf["START_CMD"] or f"cd .nexvia-out && exec dotnet {shlex.quote(self.dotnet_dll)}"

    # -- process types --
    def unit_text(self, name, port, env_path):
        site = self.site
        limits = {"MemoryMax": site.web("WEB_CGROUP_MAX") or "1G", "MemoryHigh": site.web("WEB_CGROUP_HIGH"),
                  "CPUQuota": site.web("WEB_CPU_QUOTA") or "100%"}
        env = {**{k: v for k, v in self.env.items() if k not in RESERVED_ENV}, "PORT": str(port),
               "HOST": "127.0.0.1", "HOSTNAME": "127.0.0.1", "PATH": self.path,
               "HOME": os.path.join(site.app, "home"), "ASPNETCORE_URLS": f"http://127.0.0.1:{port}"}
        env.setdefault("NODE_ENV", "production")
        env.setdefault("DOTNET_ROLL_FORWARD", "Major")  # older projects run on the installed runtime
        env.setdefault("ASPNETCORE_FORWARDEDHEADERS_ENABLED", "true")
        write_atomic(env_path, env_file_text(env))
        return "\n".join([
            "[Unit]", f"Description=NexviaCP app backend for {site.domain} ({self.type})",
            "After=network-online.target", "StartLimitIntervalSec=300", "StartLimitBurst=10", "",
            "[Service]", "Type=simple", f"User={site.user}", f"Group={site.user}",
            f"WorkingDirectory={self.work}", f"# PORT={port}", f"EnvironmentFile={env_path}",
            f"ExecStart=/bin/bash -c {sd_quote(self.start)}", "Restart=always", "RestartSec=3",
            "TimeoutStopSec=15", "NoNewPrivileges=yes", "PrivateTmp=yes", "ProtectSystem=full",
            "ProtectKernelTunables=yes", "ProtectControlGroups=yes", "RestrictSUIDSGID=yes", "TasksMax=512",
            *[f"{k}={v}" for k, v in limits.items() if v], "",
            "[Install]", "WantedBy=multi-user.target", ""])

    def start_unit(self, name, port, env_path, directory=UNIT_DIR, timeout=60):
        write_atomic(os.path.join(directory, name + ".service"), self.unit_text(name, port, env_path), 0o644)
        run(["systemctl", "daemon-reload"])
        run(["systemctl", "reset-failed", name])
        run(["systemctl", "restart", name])

        def alive():
            out = run(["systemctl", "show", name, "-p", "NRestarts", "--value"]).stdout.strip()
            return not out.isdigit() or int(out) < 2
        return healthy(port, self.site.domain, timeout, alive)

    def publish_process(self):
        site = self.site
        self.step("start", f"Yeni sürüm deneniyor: {self.start}")
        trial = f"nexvia-try-{site.id}"
        trial_env = os.path.join(site.state, "trial.env")
        since = f"@{int(time.time())}"
        port = trial_port = None
        try:
            with flock(PORT_LOCK):
                port = site.web("APP_BACKEND_PORT")
                if not port.isdigit() or site.web("APP_TYPE") == "docker" or port in ports_of_others(site):
                    port = alloc_port(site)
                port = int(port)
                trial_port = alloc_port(site, (port,))
                write_atomic(os.path.join(site.state, "port"), str(port))
                # Units under /run disappear by themselves after a reboot. The
                # port is in use before the lock is released or the start failed.
                os.makedirs("/run/systemd/system", exist_ok=True)
                ok, why = self.start_unit(trial, trial_port, trial_env, "/run/systemd/system")
            self.journal(trial, since)
            if not ok:
                raise DeployError(f"Yeni sürüm açılmadı: {why}")

            self.step("switch", "Canlıya alınıyor")
            template = TEMPLATES[self.type]
            # The trial copy answers while the permanent unit restarts: no gap.
            site.set_vhost(template, trial_port, static=self.static)
            unit_path = os.path.join(UNIT_DIR, site.unit + ".service")
            env_path = os.path.join(site.state, "app.env")
            before = (read(unit_path), read(env_path))
            ok, why = self.start_unit(site.unit, port, env_path)
            if not ok:
                self.journal(site.unit, since)
                if before[0]:
                    write_atomic(unit_path, before[0], 0o644)
                    write_atomic(env_path, before[1])
                    run(["systemctl", "daemon-reload"])
                    run(["systemctl", "reset-failed", site.unit])
                    run(["systemctl", "restart", site.unit])
                    healthy(port, site.domain, 60)
                site.set_vhost(template, port, static=self.static)
                raise DeployError(f"Yeni sürüm kalıcı olarak başlatılamadı: {why}")
            run(["systemctl", "enable", "--quiet", site.unit])
            site.set_web(APP_TYPE=self.type)
            site.set_vhost(template, port, static=self.static)
            time.sleep(2)  # let requests that nginx already sent to the trial finish
        finally:
            # An error between the switch and the end must not leave the site on the
            # port of the trial, which stops here.
            if trial_port and site.web("APP_BACKEND_PORT") == str(trial_port):
                with contextlib.suppress(DeployError):
                    site.set_vhost(TEMPLATES[self.type], port, static=self.static)
            run(["systemctl", "stop", trial])
            with contextlib.suppress(OSError):
                os.unlink(f"/run/systemd/system/{trial}.service")
                os.unlink(trial_env)
            run(["systemctl", "daemon-reload"])
        self.drop_docker()

    def journal(self, unit, since):
        out = run(["journalctl", "-u", unit, "--since", since, "-n", "60", "--no-pager", "-o", "cat"]).stdout
        self.site.log(out)

    def publish_docker(self):
        self.step("build", "Docker projesi derleniyor ve başlatılıyor")
        with open(self.site.log_path, "ab") as log:
            proc = subprocess.Popen([os.path.join(BIN, "v-deploy-web-domain-docker"), self.site.user,
                                     self.site.domain, self.work, self.release],
                                    stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
            lines = copy_output(proc.stdout, log).split("\n")
        last = next((line.strip() for line in reversed(lines) if line.strip()), "")
        if proc.wait() or not re.match(r"^PORT=\d+$", last):
            raise DeployError(last.removeprefix("Error: ")[:300] or "Docker başlatılamadı")
        self.step("switch", "Canlıya alınıyor")
        self.site.set_web(APP_TYPE="docker")
        self.site.set_vhost(TEMPLATES["docker"], last[5:])
        remove_unit(self.site)

    def stop_backends(self):
        self.step("switch", "Canlıya alınıyor")
        self.site.set_web(APP_TYPE="")

    def drop_docker(self):
        if self.type != "docker":
            self.site.panel("v-delete-web-domain-docker", self.site.user, self.site.domain, "keep", check=False)

    def go(self):
        site = self.site
        self.files = []
        self.clone()
        self.detect()
        if self.type == "docker":
            self.publish_docker()
        elif self.type == "static":
            if self.has("package.json"):
                self.node_build()
            elif self.conf["BUILD_CMD"]:
                self.step("build", "Proje derleniyor")
                self.build(self.conf["BUILD_CMD"], error="Derleme başarısız oldu")
            self.publish_static()
        elif self.type == "php":
            self.php_build()
            self.publish_php()
        else:
            getattr(self, f"{self.type}_build")()
            if self.type == "node" and self.node_is_static():
                self.type = "static"
                site.set_status(type="static")
                site.log("Sunucu kodu yok; statik site olarak yayınlanıyor")
                self.publish_static()
        if self.type not in ("docker", "static", "php"):
            if self.type == "node":
                self.persist()
            self.start = getattr(self, f"{self.type}_start")()
            self.publish_process()
        if self.type in ("static", "php"):
            remove_unit(site)
            self.drop_docker()
            # Sources are kept for rollback; dependencies would only eat quota.
            if self.type == "static":
                site.as_user(["find", self.dir, "-name", "node_modules", "-type", "d", "-prune",
                              "-exec", "rm", "-rf", "{}", "+"])


def remove_unit(site):
    path = os.path.join(UNIT_DIR, site.unit + ".service")
    if os.path.exists(path):
        run(["systemctl", "disable", "--now", site.unit])
        os.unlink(path)
        run(["systemctl", "daemon-reload"])


def finish(site, dep):
    """Record the release and remove the ones beyond KEEP_RELEASES."""
    meta = site.releases()
    status = site.status
    if dep.release not in meta:
        meta[dep.release] = {"commit": status["commit"], "message": status["message"], "type": dep.type,
                             "files": dep.files, "path": dep.path, "start": getattr(dep, "start", ""),
                             "root": dep.conf["ROOT_DIR"], "static": dep.static,
                             "output": getattr(dep, "output", dep.conf["OUTPUT_DIR"])}
    for old in sorted(meta, reverse=True)[KEEP_RELEASES:]:
        if old != dep.release:
            del meta[old]
    site.save_releases(meta)
    names = site.as_user(["ls", "-1", f"{site.app}/releases"]).stdout.split()
    for name in names:
        if re.match(r"^\d{14}$", name) and name not in meta:
            site.as_user(["rm", "-rf", "--", f"{site.app}/releases/{name}"])


def execute(site, trigger, action):
    """Run ACTION(Deploy) with status, log and error handling. True on success."""
    release = time.strftime("%Y%m%d%H%M%S")
    site.set_status(state="building", step="", release=release, trigger=trigger, started=int(time.time()),
                    finished=0, error="", commit="", message="")
    write_atomic(site.log_path, time.strftime("%Y-%m-%d %H:%M:%S") + f" dağıtım başladı ({trigger})\n")
    dep = None
    try:
        site.prepare_dirs()
        dep = Deploy(site, release, trigger)
        action(dep)
        finish(site, dep)
        site.panel("v-purge-web-domain-cache", site.user, site.domain, check=False)
        site.log("\nYayında.")
        site.set_status(state="live", step="done", finished=int(time.time()), live_release=dep.release)
        return True
    except (DeployError, subprocess.TimeoutExpired, OSError, KeyError, ValueError, TypeError) as err:
        text = str(err) if isinstance(err, DeployError) else f"Beklenmeyen hata: {type(err).__name__}"
        site.log(f"\nHATA: {text}" + ("" if isinstance(err, DeployError) else f" {err}"))
        site.set_status(state="failed", finished=int(time.time()), error=text)
        if dep and dep.release == release:
            site.as_user(["rm", "-rf", "--", dep.dir])
        if trigger != "panel":
            site.panel("v-add-user-notification", site.user, "Dağıtım başarısız",
                       f"{site.domain}: {text}", check=False)
        return False
    finally:
        log = read(site.log_path)
        if len(log) > LOG_LIMIT:
            write_atomic(site.log_path, "[...]\n" + log[-LOG_LIMIT:])
        with contextlib.suppress(OSError):
            os.unlink(os.path.join(site.state, "build.env"))


# ------------------------------------------------------------- commands ----

def cmd_save(site):
    data = json.loads(sys.stdin.read(65536))
    conf, embedded = clean_settings(data)
    if conf["APP_TYPE"] == "docker" and site.user != os.environ.get("ROOT_USER", "admin") and not re.search(
            r"^CUSTOMER_DOCKER='yes'", read(os.path.join(HESTIA, "conf/hestia.conf")), re.M):
        raise DeployError("Docker bu sunucuda müşterilere kapalı")
    check_public_host(conf["REPO"])
    token = str(data.get("token") or embedded).strip()
    if token not in ("", "-") and not re.match(r"^[\x21-\x7e]{8,400}$", token):
        raise DeployError("Erişim jetonu geçersiz")
    site.init_state()
    path = os.path.join(site.state, "token")
    old = site.conf["REPO"]
    same_host = old and urllib.parse.urlsplit(old).netloc == urllib.parse.urlsplit(conf["REPO"]).netloc
    if token == "-" or not token and old and not same_host:
        with contextlib.suppress(FileNotFoundError):  # never send a token to another host
            os.unlink(path)
    elif token:
        write_atomic(path, token)
    site.save_conf(conf)
    if not site.web("GIT_DEPLOY_SECRET"):
        site.set_web(GIT_DEPLOY_SECRET=secrets.token_hex(32))


def cmd_schedule(site, trigger="panel"):
    if not site.conf["REPO"]:
        raise DeployError("Önce depo ayarlarını kaydedin")
    write_atomic(os.path.join(site.state, "pending"), trigger)
    if not worker_running(site):
        site.set_status(state="queued", step="", error="", trigger=trigger)
    res = run(["systemd-run", "--quiet", "--collect", "--no-block",
               f"--unit=nexvia-deploy-{site.id}-{secrets.token_hex(4)}", "--property=TimeoutStopSec=30",
               os.path.join(BIN, "v-deploy-web-domain"), site.user, site.domain, "pending"])
    if res.returncode:
        site.set_status(state="failed", error="Dağıtım başlatılamadı")
        raise DeployError("Dağıtım başlatılamadı")


def cmd_deploy(site, trigger="cli"):
    """Deploy now. With "pending" only when a request is still waiting, so one
    of several queued workers handles everything that arrived in the meantime."""
    if not site.conf["REPO"]:
        raise DeployError("Önce depo ayarlarını kaydedin")
    pending = os.path.join(site.state, "pending")
    with flock(os.path.join(site.state, "lock")):
        if trigger == "pending":
            if not os.path.exists(pending):
                return
            trigger = read(pending) or "panel"
        with contextlib.suppress(FileNotFoundError):
            os.unlink(pending)
        with build_slot(site.user):
            if not execute(site, trigger, Deploy.go):
                raise DeployError(site.status["error"])


def cmd_rollback(site, release):
    if not re.match(r"^\d{14}$", release) or release not in site.releases():
        raise DeployError("Sürüm bulunamadı")
    info = site.releases()[release]

    def back(dep):
        site.log(f"Eski sürüme dönülüyor: {release}")
        site.set_status(commit=info["commit"], message=info["message"], type=info["type"])
        dep.release, dep.type, dep.path, dep.start = release, info["type"], info["path"], info["start"]
        dep.dir = os.path.join(site.app, "releases", release)
        dep.work = os.path.join(dep.dir, info["root"]) if info["root"] else dep.dir
        dep.files, dep.scan, dep.static = info["files"], {"output_dir": ""}, info.get("static", [])
        dep.conf["OUTPUT_DIR"] = info.get("output", dep.conf["OUTPUT_DIR"])
        if site.as_user(["test", "-d", dep.work]).returncode:
            raise DeployError("Bu sürümün dosyaları silinmiş")
        dep.env = parse_env(site.user_read(os.path.join(site.docroot, ".env")))
        if dep.type == "docker":
            dep.publish_docker()
        elif dep.type == "static":
            dep.publish_static()
            remove_unit(site)
            dep.drop_docker()
        elif dep.type == "php":
            dep.publish_php()
            remove_unit(site)
            dep.drop_docker()
        else:
            dep.publish_process()

    with flock(os.path.join(site.state, "lock")):
        if not execute(site, "rollback", back):
            raise DeployError(site.status["error"])


def worker_running(site):
    try:
        with open(os.path.join(site.state, "lock"), "a") as fh:
            fcntl.flock(fh, fcntl.LOCK_EX | fcntl.LOCK_NB)
        return False
    except BlockingIOError:
        return True
    except OSError:
        return False


def site_info(site):
    status = site.status
    if status["state"] in ("queued", "building") and not worker_running(site) and not run(
            ["systemctl", "list-units", "--no-legend", "--plain", f"nexvia-deploy-{site.id}-*"]).stdout.strip():
        status = site.status  # it may have finished since the first read
        if status["state"] in ("queued", "building"):
            status.update(state="failed", error="Dağıtım yarıda kesildi; yeniden deneyin")
            site.set_status(**status)
    conf = site.conf
    releases = [{"release": r, "commit": v["commit"], "message": v["message"], "type": v["type"],
                 "live": r == status["live_release"]} for r, v in sorted(site.releases().items(), reverse=True)]
    return {**conf, "DOMAIN": site.domain, "HAS_TOKEN": os.path.exists(os.path.join(site.state, "token")),
            "WEBHOOK_SECRET": site.web("GIT_DEPLOY_SECRET"), "status": status, "releases": releases}


def cmd_list(site, _format="json"):
    print(json.dumps(site_info(site), ensure_ascii=False, indent=1))


def cmd_list_all(user):
    """Every web domain of USER at once, for the overview page."""
    domains = re.findall(r"^DOMAIN='([^']+)'", read(os.path.join(HESTIA, "data/users", user, "web.conf")), re.M)
    print(json.dumps({d: site_info(Site(user, d)) for d in domains}, ensure_ascii=False, indent=1))


def cmd_log(site, lines="400"):
    count = min(5000, int(lines)) if lines.isdigit() else 400
    text = re.sub(r"\x1b\[[0-9;?]*[A-Za-z]", "", read(site.log_path))
    print("\n".join(text.splitlines()[-count:]))


def kill_worker(site):
    """Stop queued and running deploys of this domain."""
    with contextlib.suppress(OSError):
        os.unlink(os.path.join(site.state, "pending"))
    run(["systemctl", "stop", f"nexvia-deploy-{site.id}-*", f"nexvia-build-{site.id}.service",
         f"nexvia-try-{site.id}.service"])


def cmd_power(site, action):
    """Suspend (stop) or unsuspend (start) whatever serves the domain."""
    if action not in ("stop", "start"):
        raise DeployError("Geçersiz işlem")
    if action == "stop":
        kill_worker(site)
    if os.path.exists(os.path.join(UNIT_DIR, site.unit + ".service")):
        run(["systemctl", "disable" if action == "stop" else "enable", "--quiet", "--now", site.unit])
        port = read(os.path.join(site.state, "port")).strip()
        if port:  # a deploy stopped halfway may have left the trial port
            site.set_web(APP_BACKEND_PORT=port)
    site.panel("v-delete-web-domain-docker", site.user, site.domain, action, check=False)


def cmd_restore(site):
    """After a backup was unpacked: bring the application back up. Files and
    settings are in place, but units, containers and ports belong to this server."""
    live = site.status["live_release"]
    site.set_status(state="idle", step="")
    here = site.as_user(["ls", "-1", f"{site.app}/releases"], stderr=subprocess.DEVNULL).stdout.split()
    meta = {k: v for k, v in site.releases().items() if k in here}
    site.save_releases(meta)
    kind = meta.get(live, {}).get("type", "")
    if live in meta and kind in ("static", "php"):  # served from public_html, already restored
        site.set_status(state="live", step="done")
        return
    if live in meta:
        try:
            return cmd_rollback(site, live)
        except DeployError as err:
            print(f"Yedekteki sürüm açılamadı ({err}); depodan yeniden kuruluyor", file=sys.stderr)
    if live and site.conf["REPO"]:
        cmd_deploy(site, "restore")


def cmd_purge(site):
    """The domain is being deleted: remove everything, Docker volumes included."""
    kill_worker(site)
    remove_unit(site)
    res = site.panel("v-delete-web-domain-docker", site.user, site.domain, "volumes", check=False)
    if res.returncode == 0:  # otherwise keep the id that finds the containers
        shutil.rmtree(site.state, ignore_errors=True)


def cmd_delete(site):
    kill_worker(site)
    with flock(os.path.join(site.state, "lock")) if os.path.isdir(site.state) else contextlib.nullcontext():
        remove_unit(site)
        site.panel("v-delete-web-domain-docker", site.user, site.domain, "keep", check=False)
        site.set_web(APP_TYPE="", GIT_DEPLOY_SECRET=secrets.token_hex(32))
        site.set_vhost("default", "")
        site.check_paths()
        site.as_user(["rm", "-rf", "--", f"{site.app}/releases", f"{site.app}/home"])  # app/shared stays
        # docker/ keeps the id that finds the customer's data volumes again.
        for name in ("deploy.conf", "token", "status.json", "releases.json", "deploy.log", "app.env", "port", "pending", "docroot"):
            with contextlib.suppress(FileNotFoundError):
                os.unlink(os.path.join(site.state, name))


def find_owner(domain):
    for path in glob_users("web.conf"):
        if any(line.startswith(f"DOMAIN='{domain}' ") for line in read(path).splitlines()):
            return os.path.basename(os.path.dirname(path))
    return ""


def cmd_webhook(domain, signature, delivery):
    payload = sys.stdin.buffer.read(5 * 1024 * 1024 + 1)
    if len(payload) > 5 * 1024 * 1024 or not re.match(r"^[A-Za-z0-9-]{8,64}$", delivery):
        return 1
    user = find_owner(domain)
    site = Site(user or "-", domain)
    secret = site.web("GIT_DEPLOY_SECRET") if user else ""
    good = "sha256=" + hmac.new((secret or secrets.token_hex(32)).encode(), payload, hashlib.sha256).hexdigest()
    if not hmac.compare_digest(good.encode(), signature.encode()) or not secret or not site.conf["REPO"]:
        return 1
    if site.web("SUSPENDED") == "yes":
        return 0
    try:
        if payload.startswith(b"payload="):  # GitHub's form-encoded content type
            payload = urllib.parse.parse_qs(payload.decode())["payload"][0]
        data = json.loads(payload)
    except (ValueError, KeyError):
        return 1
    if data.get("ref") != f"refs/heads/{site.conf['BRANCH']}" or data.get("deleted"):
        return 0  # ping, tag or another branch
    seen = os.path.join(site.state, "deliveries")
    with flock(os.path.join(site.state, "deliveries.lock")):
        known = read(seen).split()
        if delivery in known:
            return 0
        write_atomic(seen, "\n".join((known + [delivery])[-200:]) + "\n")
    cmd_schedule(site, "github")
    return 0


def server_ips():
    ips = set()
    base = os.path.join(HESTIA, "data/ips")
    for name in os.listdir(base) if os.path.isdir(base) else []:
        nat = re.search(r"^NAT='([^']+)'", read(os.path.join(base, name)), re.M)
        ips.add(nat.group(1) if nat else name)
    return sorted(ips)


def resolve(name):
    """A/AAAA records from public resolvers (the local one may be overridden)."""
    found = set()
    for server in ("1.1.1.1", "8.8.8.8"):
        for kind in ("A", "AAAA"):
            out = run(["dig", "+short", "+time=2", "+tries=1", f"@{server}", kind, name],
                      stderr=subprocess.DEVNULL).stdout
            for line in out.split():
                with contextlib.suppress(ValueError):
                    found.add(str(ipaddress.ip_address(line)))
        if found:
            break
    return sorted(found)


def is_cloudflare(ips):
    nets = [ipaddress.ip_network(n) for n in (
        "173.245.48.0/20", "103.21.244.0/22", "103.22.200.0/22", "103.31.4.0/22", "141.101.64.0/18",
        "108.162.192.0/18", "190.93.240.0/20", "188.114.96.0/20", "197.234.240.0/22", "198.41.128.0/17",
        "162.158.0.0/15", "104.16.0.0/13", "104.24.0.0/14", "172.64.0.0/13", "131.0.72.0/22",
        "2400:cb00::/32", "2606:4700::/32", "2803:f800::/32", "2405:b500::/32", "2405:8100::/32",
        "2a06:98c0::/29", "2c0f:f248::/32")]
    return bool(ips) and all(any(ipaddress.ip_address(i) in n for n in nets) for i in ips)


def dns_state(name):
    """here | cloudflare | elsewhere | none"""
    ips = resolve(name)
    if not ips:
        return "none", ips
    if set(ips) <= set(server_ips()):
        return "here", ips
    return ("cloudflare" if is_cloudflare(ips) else "elsewhere"), ips


def cmd_dns(site, _format="json"):
    state, ips = dns_state(site.domain.encode("idna").decode())
    expected = server_ips()
    text = {"here": "Domain bu sunucuya yönlendirilmiş.",
            "cloudflare": "Domain Cloudflare üzerinden geliyor; Cloudflare'deki A kaydının bu sunucuyu göstermesi gerekir.",
            "elsewhere": "Domain başka bir sunucuyu gösteriyor. DNS'teki A kaydını değiştirin; eski A/AAAA kayıtlarını silin.",
            "none": "Domain için DNS kaydı bulunamadı. A kaydı ekleyin; yayılması birkaç saat sürebilir."}[state]
    print(json.dumps({"domain": site.domain, "expected": expected, "resolved": ips, "points_here": state == "here",
                      "cloudflare": state == "cloudflare", "ssl": site.web("SSL") == "yes", "message": text},
                     ensure_ascii=False))


def main():
    os.umask(0o077)
    command, *args = sys.argv[1:]
    try:
        if command == "webhook":
            sys.exit(cmd_webhook(*args))
        if command == "dns-state":  # for v-process-auto-le-queue
            print(dns_state(args[0])[0])
            return
        if command == "list-all":
            cmd_list_all(args[0])
            return
        site = Site(args[0], args[1])
        {"save": cmd_save, "schedule": cmd_schedule, "deploy": cmd_deploy, "rollback": cmd_rollback,
         "list": cmd_list, "log": cmd_log, "delete": cmd_delete, "dns": cmd_dns, "power": cmd_power,
         "purge": cmd_purge, "restore": cmd_restore}[command](site, *args[2:])
    except DeployError as err:
        print(f"Error: {err}")
        sys.exit(2)
    except ValueError:
        print("Error: Geçersiz istek")
        sys.exit(2)


if __name__ == "__main__":
    main()
