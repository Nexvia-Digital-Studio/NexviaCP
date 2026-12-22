#!/usr/bin/env python3
"""
Customer (non-admin) panel authorization regression tests.

Part 1 (PHP, always runs): boots the real panel PHP code under the PHP
built-in web server with every v-* command replaced by a recording mock,
logs in as a regular customer and checks that

  * admin-only pages and actions are refused server-side (not only hidden),
  * the customer cannot change admin-owned settings (resource limits,
    admin-only templates, .env secret manager, DB auto-sync, demo sites),
  * ownership gates stop the request instead of running on,
  * suspended/read-only and demoted sessions are enforced on every request,
  * the menu/buttons a customer sees match what the backend allows.

Part 2 (bash, runs only as root because it needs a real unix user for
user_exec/setpriv): runs the hardened root-side scripts against a planted
symlink and checks that root never reads, chowns or rewrites the target.

Usage: python3 tests/test_customer_panel_authz.py
"""

import html
import http.client
import json
import os
import pwd
import re
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.parse

REPO = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))

PASSED = 0
FAILED = []


def check(cond, name, details=""):
    global PASSED
    if cond:
        PASSED += 1
        print(f"  PASS  {name}")
    else:
        FAILED.append((name, details))
        print(f"  FAIL  {name}")
        if details:
            print(f"        {details}")


# ---------------------------------------------------------------------------
# Part 1: PHP panel under a mocked command layer
# ---------------------------------------------------------------------------

MOCK_SCRIPT = r'''#!/usr/bin/env python3
import json, os, sys
cmd = os.path.basename(sys.argv[0])
args = sys.argv[1:]
with open(os.environ["NX_MOCK_LOG"], "a") as fh:
    fh.write(json.dumps([cmd] + args) + "\n")
stdin_data = ""
if (
    cmd in ("v-save-web-domain-deploy", "v-check-web-domain-webhook")
    or (cmd == "v-set-web-domain-env" and len(args) >= 4 and args[3] == "-")
):
    try:
        stdin_data = sys.stdin.read()
    except Exception:
        stdin_data = ""
    if "NX_MOCK_STDIN_LOG" in os.environ:
        with open(os.environ["NX_MOCK_STDIN_LOG"], "a") as fh:
            fh.write(json.dumps({"cmd": cmd, "args": args, "stdin": stdin_data}) + "\n")
fx = json.load(open(os.environ["NX_MOCK_FIXTURES"]))
def out(obj, rc=0):
    print(json.dumps(obj) if not isinstance(obj, str) else obj)
    sys.exit(rc)
users = fx["users"]
if cmd == "v-list-sys-config":
    out({"config": fx["config"]})
if cmd == "v-list-users":
    out(users)
if cmd == "v-list-user":
    u = args[0] if args else ""
    if u in users:
        out({u: users[u]})
    out("Error: user doesn't exist", 3)
if cmd == "v-list-web-domains":
    out(fx["web"].get(args[0], {}))
if cmd == "v-list-web-domain":
    u, d = args[0], args[1]
    doms = fx["web"].get(u, {})
    if d in doms:
        out({d: doms[d]})
    out("Error: web domain " + d + " doesn't exist", 3)
if cmd in ("v-list-web-templates", "v-list-web-templates-proxy"):
    out(fx["templates"])
if cmd == "v-list-web-domain-apps":
    out(fx.get("web_domain_apps", {}))
if cmd == "v-list-docker-app-databases":
    out(fx.get("docker_dbs", {}))
if cmd == "v-list-web-domain-deploy":
    u, d = args[0], args[1]
    out(fx.get("deploy", {}).get(f"{u}:{d}", {
        "conf": {"REPO": "", "BRANCH": "main", "APP_TYPE": "auto"},
        "status": {"state": "idle", "step": "", "release": "", "commit": "", "message": "",
                   "trigger": "", "started": 0, "finished": 0, "type": "", "error": "", "live_release": ""},
        "releases": [],
        "HAS_TOKEN": False,
        "WEBHOOK_SECRET": "",
    }))
if cmd == "v-list-web-domain-deploy-log":
    u, d = args[0], args[1]
    out(fx.get("deploy_log", {}).get(f"{u}:{d}", ""))
if cmd == "v-check-web-domain-dns":
    u, d = args[0], args[1]
    out(fx.get("deploy_dns", {}).get(f"{u}:{d}", {
        "domain": d, "expected": ["192.0.2.10"], "resolved": ["192.0.2.10"],
        "points_here": True, "cloudflare": False, "ssl": False, "message": "DNS OK",
    }))
if cmd == "v-list-web-domain-env":
    u, d = args[0], args[1]
    out(fx.get("domain_env", {}).get(f"{u}:{d}", {}))
if cmd == "v-check-web-domain-webhook":
    d = args[0] if args else ""
    allowed = fx.get("webhook_accept", [])
    sys.exit(0 if d in allowed else 10)
if cmd == "v-list-dns-domains":
    out(fx.get("dns", {}).get(args[0], {}))
if cmd == "v-list-mail-domains":
    out(fx.get("mail", {}).get(args[0], {}))
if cmd == "v-list-databases":
    out(fx.get("db", {}).get(args[0], {}))
if cmd == "v-list-cron-jobs":
    out(fx.get("cron", {}).get(args[0], {}))
if cmd == "v-list-user-backups":
    out(fx.get("backups", {}).get(args[0], {}))
if cmd == "v-list-user-stats":
    out(fx.get("stats", {}).get(args[0], {}))
if cmd == "v-list-users-stats":
    out(fx.get("users_stats", {}))
if cmd in ("v-list-web-templates-backend", "v-list-web-stats", "v-list-user-ips",
           "v-list-sys-ips", "v-list-user-notifications"):
    out({})
if cmd == "v-get-sys-sso-key":
    sys.exit(2)
out({})
'''

VENDOR_SHIM = r'''<?php
namespace Hestiacp\quoteshellarg {
	if (!function_exists(__NAMESPACE__ . "\\quoteshellarg")) {
		function quoteshellarg($arg) { return escapeshellarg((string) $arg); }
	}
}
'''

LOGIN_HELPER = r'''<?php
// Test-only session bootstrap (never shipped): logs the client in as ?u=
session_start();
$_SESSION = [];
$u = $_GET["u"] ?? "musteri";
$_SESSION["user"] = $u;
$_SESSION["userContext"] = $_GET["ctx"] ?? "user";
$_SESSION["look"] = $_GET["look"] ?? "";
$_SESSION["token"] = "testtoken0123456789abcdef";
$_SESSION["LAST_ACTIVITY"] = time();
$_SESSION["INACTIVE_SESSION_TIMEOUT"] = 60;
$_SESSION["VERSION"] = "1.10.0";
$_SESSION["DISABLE_IP_CHECK"] = "yes";
$_SESSION["userSortOrder"] = "name";
$_SESSION["language"] = "en";
echo "ok";
'''

TOKEN = "testtoken0123456789abcdef"


def user_record(role="user", suspended="no"):
    rec = {
        "NAME": "Test", "ROLE": role, "SUSPENDED": suspended, "SHELL": "nologin",
        "LANGUAGE": "en", "THEME": "dark", "PACKAGE": "default", "CONTACT": "t@example.com",
        "WEB_TEMPLATE": "default", "BACKEND_TEMPLATE": "default", "PROXY_TEMPLATE": "default",
        "SUSPENDED_USERS": "0", "U_USERS": "1", "U_DISK": "0", "DISK_QUOTA": "unlimited",
        "U_BANDWIDTH": "0", "BANDWIDTH": "unlimited", "NOTIFICATIONS": "no",
    }
    for k in ("WEB_DOMAINS", "WEB_ALIASES", "DNS_DOMAINS", "DNS_RECORDS", "MAIL_DOMAINS",
              "MAIL_ACCOUNTS", "DATABASES", "CRON_JOBS", "BACKUPS"):
        rec[k] = "unlimited"
        rec["U_" + k] = "0"
        rec["SUSPENDED_" + k.split("_")[0]] = "0"
    return rec


def web_record(tpl="default"):
    return {
        "IP": "192.0.2.10", "TPL": tpl, "ALIAS": "", "SSL": "no", "LETSENCRYPT": "no",
        "PROXY": "default", "PROXY_EXT": "", "STATS": "", "STATS_USER": "",
        "BACKEND": "default", "SUSPENDED": "no", "TIME": "00:00:00", "DATE": "2026-01-01",
        "REDIRECT": "", "FTP_USER": "", "FTP_PATH": "", "CUSTOM_DOCROOT": "",
        "WEB_CGROUP_HIGH": "512M", "WEB_CGROUP_MAX": "1G", "WEB_CPU_QUOTA": "50%",
    }


def fixtures():
    return {
        "users": {
            "admin": user_record("admin"),
            "musteri": user_record("user"),
            "askida": user_record("user", "yes"),
            "eskiadmin": user_record("user"),
        },
        "web": {
            "admin": {"admin.example": web_record()},
            "musteri": {"musteri.example": web_record()},
            "askida": {"askida.example": web_record()},
            "baskasi": {"baskasi.example": web_record()},
        },
        "templates": ["default", "hosting", "docker-ui", "docker-app", "panelproxy"],
        "config": {
            "VERSION": "1.10.0", "RELEASE_BRANCH": "release", "DEBUG_MODE": "false",
            "POLICY_CSRF_STRICTNESS": "0", "POLICY_USER_VIEW_SUSPENDED": "yes",
            "POLICY_USER_EDIT_WEB_TEMPLATES": "yes", "POLICY_SYSTEM_PROTECTED_ADMIN": "no",
            "POLICY_SYSTEM_HIDE_SERVICES": "no", "INACTIVE_SESSION_TIMEOUT": "60",
            "ROOT_USER": "admin", "WEB_SYSTEM": "nginx", "PROXY_SYSTEM": "", "WEB_BACKEND": "",
            "DNS_SYSTEM": "", "MAIL_SYSTEM": "", "DB_SYSTEM": "mysql", "FILE_MANAGER": "false",
            "WEB_TERMINAL": "false", "HIDE_DOCS": "yes", "LANGUAGE": "en", "THEME": "dark",
            "DISABLE_IP_CHECK": "yes", "LOGIN_STYLE": "default", "APP_NAME": "NexviaCP",
        },
    }


class Panel:
    def __init__(self):
        self.tmp = tempfile.mkdtemp(prefix="nx-authz-")
        self.web = os.path.join(self.tmp, "web")
        shutil.copytree(os.path.join(REPO, "web"), self.web,
                        ignore=shutil.ignore_patterns("node_modules", "fm"))
        mockbin = os.path.join(self.tmp, "mockbin")
        os.makedirs(mockbin)
        dispatcher = os.path.join(self.tmp, "mock.py")
        with open(dispatcher, "w") as fh:
            fh.write(MOCK_SCRIPT)
        os.chmod(dispatcher, 0o755)
        names = set(os.listdir(os.path.join(REPO, "bin")))
        for root, _, files in os.walk(os.path.join(REPO, "web")):
            for f in files:
                if f.endswith(".php"):
                    with open(os.path.join(root, f), errors="ignore") as fh:
                        names.update(re.findall(r"\bv-[a-z0-9-]+", fh.read()))
        for n in names:
            if re.match(r"^v-[a-z0-9-]+$", n):
                os.symlink(dispatcher, os.path.join(mockbin, n))
        main = os.path.join(self.web, "inc", "main.php")
        src = open(main).read()
        src = src.replace('define("HESTIA_CMD", "/usr/bin/sudo /usr/local/hestia/bin/");',
                          'define("HESTIA_CMD", "' + mockbin + '/");')
        open(main, "w").write(src)
        wh_deploy = os.path.join(self.web, "webhook", "deploy", "index.php")
        if os.path.exists(wh_deploy):
            wsrc = open(wh_deploy).read()
            wsrc = wsrc.replace("/usr/bin/sudo /usr/local/hestia/bin/", mockbin + "/")
            open(wh_deploy, "w").write(wsrc)
        os.makedirs(os.path.join(self.web, "inc", "vendor"), exist_ok=True)
        with open(os.path.join(self.web, "inc", "vendor", "autoload.php"), "w") as fh:
            fh.write(VENDOR_SHIM)
        os.makedirs(os.path.join(self.web, "__t"))
        with open(os.path.join(self.web, "__t", "login.php"), "w") as fh:
            fh.write(LOGIN_HELPER)
        self.log = os.path.join(self.tmp, "calls.log")
        self.stdin_log = os.path.join(self.tmp, "stdin.log")
        self.fx = os.path.join(self.tmp, "fixtures.json")
        self.write_fixtures(fixtures())
        prepend = os.path.join(self.tmp, "prepend.php")
        with open(prepend, "w") as fh:
            fh.write('<?php $_SERVER["HESTIA"] = ' + json.dumps(self.tmp) + ';\n')
        sess = os.path.join(self.tmp, "sessions")
        os.makedirs(sess)
        with socket.socket() as s:
            s.bind(("127.0.0.1", 0))
            self.port = s.getsockname()[1]
        env = dict(os.environ, NX_MOCK_LOG=self.log, NX_MOCK_STDIN_LOG=self.stdin_log,
                   NX_MOCK_FIXTURES=self.fx, HESTIA=self.tmp)
        self.proc = subprocess.Popen(
            ["php", "-d", "session.save_path=" + sess, "-d", "auto_prepend_file=" + prepend, "-d", "display_errors=0",
             "-d", "log_errors=1", "-d", "error_log=" + os.path.join(self.tmp, "php.log"),
             "-S", f"127.0.0.1:{self.port}", "-t", self.web],
            env=env, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(50):
            try:
                socket.create_connection(("127.0.0.1", self.port), timeout=0.2).close()
                break
            except OSError:
                time.sleep(0.1)
        self.cookie = ""

    def write_fixtures(self, fx):
        with open(self.fx, "w") as fh:
            json.dump(fx, fh)

    def close(self):
        self.proc.terminate()
        self.proc.wait(timeout=5)
        if os.environ.get("NX_KEEP"):
            print("  (kept " + self.tmp + ")")
            return
        shutil.rmtree(self.tmp, ignore_errors=True)

    def request(self, method, path, data=None):
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=30)
        headers = {"Host": f"127.0.0.1:{self.port}"}
        if self.cookie:
            headers["Cookie"] = self.cookie
        body = None
        if data is not None:
            body = urllib.parse.urlencode(data, doseq=True)
            headers["Content-Type"] = "application/x-www-form-urlencoded"
        conn.request(method, path, body=body, headers=headers)
        resp = conn.getresponse()
        text = resp.read().decode("utf-8", "replace")
        for k, v in resp.getheaders():
            if k.lower() == "set-cookie" and v.startswith("PHPSESSID="):
                self.cookie = v.split(";", 1)[0]
        return resp.status, resp.getheader("Location") or "", text

    def request_raw(self, method, path, body=None, extra_headers=None, with_cookie=False):
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=30)
        headers = {"Host": f"127.0.0.1:{self.port}"}
        if with_cookie and self.cookie:
            headers["Cookie"] = self.cookie
        if extra_headers:
            headers.update(extra_headers)
        conn.request(method, path, body=body, headers=headers)
        resp = conn.getresponse()
        text = resp.read().decode("utf-8", "replace")
        return resp.status, resp.getheader("Location") or "", text

    def login(self, user="musteri", ctx="user", look=""):
        self.cookie = ""
        q = urllib.parse.urlencode({"u": user, "ctx": ctx, "look": look})
        self.request("GET", "/__t/login.php?" + q)

    def reset_log(self):
        open(self.log, "w").close()
        open(self.stdin_log, "w").close()

    def calls(self):
        try:
            with open(self.log) as fh:
                return [json.loads(line) for line in fh if line.strip()]
        except FileNotFoundError:
            return []

    def stdin_calls(self):
        try:
            with open(self.stdin_log) as fh:
                return [json.loads(line) for line in fh if line.strip()]
        except FileNotFoundError:
            return []

    def called(self, cmd):
        return [c for c in self.calls() if c[0] == cmd]


ADMIN_ONLY_PAGES = [
    "/list/demo/", "/list/cache/", "/list/waf/", "/list/docker/", "/list/docker-app/",
    "/list/api/", "/list/resources/", "/list/ai-healing/", "/list/anomalies/",
    "/list/health/", "/list/notify/", "/list/domain-expiry/", "/list/cves/",
    "/list/maintenance/", "/list/mail_queue/", "/list/api-audit/", "/list/servers/",
    "/list/templates/", "/edit/server/github/", "/edit/template/",
    "/add/docker/", "/list/server/", "/list/server/preview/", "/list/rrd/", "/list/package/",
    "/add/user/", "/list/firewall/", "/list/ip/", "/list/updates/",
]

# Root-side commands a customer must never be able to trigger from the panel.
FORBIDDEN_FOR_CUSTOMER = {
    "v-add-demo-site", "v-update-demo-site", "v-delete-demo-site", "v-list-demo-sites",
    "v-apply-mysql-index", "v-add-web-domain-redis", "v-delete-web-domain-redis",
    "v-purge-web-domain-cache", "v-change-sys-mysql-slowlog", "v-list-cache-governance",
    "v-set-web-domain-env", "v-delete-web-domain-env", "v-list-web-domain-env",
    "v-change-web-domain-cgroup", "v-sync-sys-databases", "v-list-github-repos",
    "v-add-docker-app", "v-deploy-github-repo", "v-set-sys-global-whitelist",
}


def run_php_tests():
    print("\n[1] Customer panel (PHP, mocked command layer)")
    p = Panel()
    try:
        # --- admin-only pages are refused server-side -------------------
        p.login("musteri")
        for page in ADMIN_ONLY_PAGES:
            status, loc, body = p.request("GET", page)
            check(status in (301, 302, 303) and "/login" not in loc,
                  f"customer GET {page} is redirected away", f"status={status} loc={loc}")

        # --- admin-only actions do not reach a root command -------------
        p.reset_log()
        p.request("POST", "/list/demo/", {"token": TOKEN, "action": "add",
                                          "demo_repo_name": "Nexvia-private-repo",
                                          "demo_build": "1", "demo_build_cmd": "id"})
        p.request("POST", "/list/cache/", {"token": TOKEN, "apply_sql_index": "1",
                                           "target_db": "baskasi_db", "target_user": "musteri",
                                           "index_sql": "CREATE INDEX i ON t (c);"})
        p.request("POST", "/list/cache/", {"token": TOKEN, "assign_redis_db": "1",
                                           "domain_name": "musteri.example", "redis_db": "3"})
        p.request("POST", "/list/db/", {"token": TOKEN, "action_sync_db": "1"})
        p.request("POST", "/edit/web/?domain=musteri.example",
                  {"token": TOKEN, "save_env_secret": "1", "env_key": "X", "env_value": "y"})
        p.request("GET", "/edit/web/?domain=musteri.example&delete_env=1&key=X&token=" + TOKEN)
        bad = sorted({c[0] for c in p.calls()} & FORBIDDEN_FOR_CUSTOMER)
        check(not bad, "customer actions never reach admin-only root commands", f"called: {bad}")

        # --- .env manager card hidden + listing not fetched -------------
        p.reset_log()
        status, _, body = p.request("GET", "/edit/web/?domain=musteri.example")
        check(status == 200, "customer can open own domain edit page", f"status={status}")
        check("save_env_secret" not in body, "edit web: .env secret manager not rendered for customer")
        check(not p.called("v-list-web-domain-env"), "edit web: customer page does not read .env")
        opts = re.findall(r'<option value="([^"]+)"', body)
        check("docker-ui" not in opts and "panelproxy" not in opts and "docker-app" not in opts,
              "edit web: admin-only templates not offered to customer", f"options={opts}")

        # --- save without cgroup fields must not wipe limits ------------
        p.reset_log()
        save = {"token": TOKEN, "save": "1", "v_domain": "musteri.example", "v_ip": "192.0.2.10",
                "v_template": "default", "v_stats": "none"}
        p.request("POST", "/edit/web/?domain=musteri.example", save)
        check(not p.called("v-change-web-domain-cgroup"),
              "edit web: customer save does not touch RAM/CPU limits")
        p.reset_log()
        p.request("POST", "/edit/web/?domain=musteri.example",
                  dict(save, v_web_cgroup_high="unlimited", v_web_cgroup_max="unlimited",
                       v_web_cpu_quota="unlimited"))
        check(not p.called("v-change-web-domain-cgroup"),
              "edit web: customer cannot lift RAM/CPU limits with forged fields")

        # --- admin-only template rejected ---------------------------------
        p.reset_log()
        status, loc, _ = p.request("POST", "/edit/web/?domain=musteri.example",
                                   dict(save, v_template="docker-ui"))
        check(not p.called("v-change-web-domain-tpl"),
              "edit web: customer cannot switch to the docker-ui (Portainer) template")

        # --- foreign domain: ownership gate stops the request -------------
        p.reset_log()
        status, loc, _ = p.request("POST", "/edit/web/?domain=baskasi.example",
                                   dict(save, v_domain="baskasi.example", git_pull="1"))
        names = [c[0] for c in p.calls()]
        after = names[names.index("v-list-web-domain") + 1:] if "v-list-web-domain" in names else names
        check(status in (301, 302, 303) and "/list/web" in loc,
              "edit web: foreign domain redirects to /list/web/", f"status={status} loc={loc}")
        check(not [n for n in after if n not in ("v-list-sys-config", "v-list-user")],
              "edit web: nothing runs after the ownership check fails", f"after={after}")

        # --- menus/buttons match backend rules ----------------------------
        status, _, body = p.request("GET", "/list/web/")
        check(status == 200, "customer can open web list", f"status={status}")
        for href in ("/list/demo/", "/list/cache/", "/list/waf/", "/list/docker/", "/list/api/"):
            check(f'href="{href}"' not in body, f"menu: customer does not see {href}")
        check('href="/list/log-search/"' in body, "menu: customer still sees own Log Search")
        status, _, body = p.request("GET", "/list/db/")
        check("action_sync_db" not in body, "db list: admin-only Auto-Sync button hidden for customer")

        # --- admin still has the features ----------------------------------
        p.login("admin", "admin")
        status, _, body = p.request("GET", "/list/web/")
        check('href="/list/demo/"' in body, "menu: admin still sees Demo Sites")
        status, _, _ = p.request("GET", "/list/cache/")
        check(status == 200, "admin can still open the cache page", f"status={status}")
        p.reset_log()
        p.request("POST", "/edit/web/?domain=admin.example",
                  dict(save, v_domain="admin.example", v_web_cgroup_high="256M",
                       v_web_cgroup_max="512M", v_web_cpu_quota="100%"))
        check(bool(p.called("v-change-web-domain-cgroup")), "admin can still change RAM/CPU limits")
        p.reset_log()
        p.request("POST", "/edit/web/?domain=admin.example",
                  {"token": TOKEN, "save_env_secret": "1", "env_key": "X", "env_value": "y"})
        check(bool(p.called("v-set-web-domain-env")), "admin can still manage .env secrets")

        # --- suspended customer: read-only session ------------------------
        p.login("askida")
        p.reset_log()
        status, loc, _ = p.request("POST", "/add/web/", {"token": TOKEN, "ok": "1",
                                                          "v_domain": "yeni.example"})
        check(not p.called("v-add-web-domain"), "suspended (read-only) customer cannot add a domain")
        status, _, _ = p.request("GET", "/list/web/")
        check(status == 200, "suspended (read-only) customer can still view pages", f"status={status}")
        p.reset_log()
        p.request("GET", "/delete/web/?domain=askida.example&token=" + TOKEN)
        check(not p.called("v-delete-web-domain"), "suspended (read-only) customer cannot delete")

        # --- demoted admin loses access on the next request ---------------
        p.login("eskiadmin", "admin")
        p.reset_log()
        status, loc, _ = p.request("GET", "/list/demo/")
        check(status in (301, 302, 303) and "/login" in loc,
              "admin demoted while logged in is logged out on next request", f"loc={loc}")
        check(not p.called("v-list-demo-sites"), "demoted admin cannot reach admin data")

        # --- deleted user loses the session --------------------------------
        p.login("silinmis")
        status, loc, _ = p.request("GET", "/list/web/")
        check(status in (301, 302, 303) and "/login" in loc,
              "deleted account's session is destroyed", f"loc={loc}")

        # --- customer cannot suspend/unsuspend, access terminal, or read other logs ---
        p.login("musteri")
        p.reset_log()
        for ep in (
            "/suspend/web/?domain=musteri.example&token=" + TOKEN,
            "/unsuspend/web/?domain=musteri.example&token=" + TOKEN,
            "/suspend/mail/?domain=musteri.example&token=" + TOKEN,
            "/unsuspend/mail/?domain=musteri.example&token=" + TOKEN,
            "/suspend/db/?database=musteri_db&token=" + TOKEN,
            "/unsuspend/db/?database=musteri_db&token=" + TOKEN,
            "/suspend/cron/?job=1&token=" + TOKEN,
            "/unsuspend/cron/?job=1&token=" + TOKEN,
            "/suspend/dns/?domain=musteri.example&token=" + TOKEN,
            "/unsuspend/dns/?domain=musteri.example&token=" + TOKEN,
        ):
            status, loc, _ = p.request("GET", ep)
            check(status in (301, 302, 303), f"customer GET {ep.split('?')[0]} is redirected",
                  f"status={status} loc={loc}")
        p.request("POST", "/bulk/web/", {"token": TOKEN, "action": "unsuspend", "domain[]": ["musteri.example"]})
        p.request("POST", "/bulk/mail/", {"token": TOKEN, "action": "unsuspend", "domain[]": ["musteri.example"]})
        p.request("POST", "/bulk/db/", {"token": TOKEN, "action": "unsuspend", "database[]": ["musteri_db"]})
        spnd_calls = [c[0] for c in p.calls() if "suspend" in c[0]]
        check(not spnd_calls, "customer can never trigger suspend/unsuspend commands", f"called={spnd_calls}")

        # customer cannot toggle LOGIN_DISABLED via /edit/user/
        p.reset_log()
        p.request("POST", "/edit/user/?user=musteri&token=" + TOKEN,
                  {"token": TOKEN, "save": "1", "v_login_disabled": "on", "v_sort_order": "name"})
        login_dis_calls = [c for c in p.calls() if c[0] == "v-change-user-config-value" and "LOGIN_DISABLED" in c]
        check(not login_dis_calls, "customer cannot modify LOGIN_DISABLED on /edit/user/", f"called={login_dis_calls}")

        # customer cannot open /list/terminal/ when disabled
        status, loc, _ = p.request("GET", "/list/terminal/")
        check(status in (301, 302, 303) and "/list/web" in loc,
              "customer redirected away from /list/terminal/ when disabled", f"status={status} loc={loc}")

        # customer cannot stream another tenant's live logs
        p.reset_log()
        status, loc, body = p.request("GET", "/list/logs/?domain=baskasi.example&ajax=1")
        check(status == 403 and not p.called("v-stream-domain-logs"),
              "customer cannot stream another user's live logs", f"status={status} calls={p.calls()}")

        # --- sidebar counters: Admin Overview vs Impersonation vs Customer ---
        fx2 = fixtures()
        fx2["config"]["DNS_SYSTEM"] = "bind9"
        fx2["config"]["MAIL_SYSTEM"] = "exim4"
        fx2["config"]["CRON_SYSTEM"] = "cron"
        fx2["config"]["BACKUP_SYSTEM"] = "local"
        fx2["users"]["admin"].update({
            "U_USERS": "4", "U_WEB_DOMAINS": "1", "U_DNS_DOMAINS": "1", "U_MAIL_DOMAINS": "0",
            "U_MAIL_ACCOUNTS": "0", "U_DATABASES": "1", "U_CRON_JOBS": "0", "U_BACKUPS": "5",
            "BACKUPS": "5", "U_DISK": "10", "U_BANDWIDTH": "20",
        })
        fx2["users"]["musteri"].update({
            "U_WEB_DOMAINS": "3", "U_DNS_DOMAINS": "2", "U_MAIL_DOMAINS": "4",
            "U_MAIL_ACCOUNTS": "7", "U_DATABASES": "2", "U_CRON_JOBS": "5", "U_BACKUPS": "2",
            "BACKUPS": "3", "U_DISK": "100", "U_BANDWIDTH": "250",
        })
        fx2["users"]["askida"].update({
            "U_WEB_DOMAINS": "1", "U_DNS_DOMAINS": "0", "U_MAIL_DOMAINS": "1",
            "U_MAIL_ACCOUNTS": "2", "U_DATABASES": "1", "U_CRON_JOBS": "1", "U_BACKUPS": "1",
            "BACKUPS": "2", "U_DISK": "50", "U_BANDWIDTH": "30",
        })
        fx2["docker_dbs"] = {
            "app1:db1": {"APP": "app1", "DATABASE": "db1", "TYPE": "pgsql", "OWNER": "musteri", "DISK_MB": 10},
            "app2:db2": {"APP": "app2", "DATABASE": "db2", "TYPE": "pgsql", "OWNER": "baskasi", "DISK_MB": 20},
        }
        fx2["web_domain_apps"] = {
            "api1.example": {"USER": "admin", "DOMAIN": "api1.example", "TYPE": "node-js", "PORT": "3001", "STATUS": "running"},
            "api2.example": {"USER": "musteri", "DOMAIN": "api2.example", "TYPE": "docker", "PORT": "3002", "STATUS": "running"},
        }
        p.write_fixtures(fx2)

        def sidebar_badge(html, href):
            m = re.search(
                r'href="' + re.escape(href) + r'"[^>]*>.*?<span class="nx-nav-badge">([^<]+)</span>',
                html, re.S,
            )
            return m.group(1).strip() if m else None

        # 1) Admin overview sees exact aggregated counts across all 4 users + all docker DBs
        p.login("admin", "admin")
        status, _, body = p.request("GET", "/list/user/")
        check(status == 200, "admin overview /list/user/ renders", f"status={status}")
        check(sidebar_badge(body, "/list/user/") == "4", "admin sidebar Users badge == 4", f"got={sidebar_badge(body, '/list/user/')}")
        check(sidebar_badge(body, "/list/web/") == "5", "admin sidebar Web badge == 5 (aggregated)", f"got={sidebar_badge(body, '/list/web/')}")
        check(sidebar_badge(body, "/list/dns/") == "3", "admin sidebar DNS badge == 3 (aggregated)", f"got={sidebar_badge(body, '/list/dns/')}")
        check(sidebar_badge(body, "/list/mail/") == "5", "admin sidebar Mail badge == 5 (aggregated)", f"got={sidebar_badge(body, '/list/mail/')}")
        check(sidebar_badge(body, "/list/db/") == "6", "admin sidebar DB badge == 6 (4 Hestia + 2 Docker)", f"got={sidebar_badge(body, '/list/db/')}")
        check(sidebar_badge(body, "/list/cron/") == "6", "admin sidebar Cron badge == 6 (aggregated)", f"got={sidebar_badge(body, '/list/cron/')}")
        check(sidebar_badge(body, "/list/backup/") == "8", "admin sidebar Backups badge == 8 (aggregated, not 5/5)", f"got={sidebar_badge(body, '/list/backup/')}")
        check(sidebar_badge(body, "/list/api/") == "2", "admin sidebar API Services badge == 2 (no double count)", f"got={sidebar_badge(body, '/list/api/')}")
        body_txt = html.unescape(body)
        check("160.00 mb" in body_txt and "300.00 mb" in body_txt,
              "admin sidebar footer shows aggregated disk (160 mb) & bandwidth (300 mb)")

        # 2) Customer login sees strictly own counts + own docker DB only
        p.login("musteri", "user")
        status, _, body = p.request("GET", "/list/web/")
        check(sidebar_badge(body, "/list/user/") is None, "customer sidebar hides Users")
        check(sidebar_badge(body, "/list/web/") == "3", "customer sidebar Web badge == 3", f"got={sidebar_badge(body, '/list/web/')}")
        check(sidebar_badge(body, "/list/dns/") == "2", "customer sidebar DNS badge == 2", f"got={sidebar_badge(body, '/list/dns/')}")
        check(sidebar_badge(body, "/list/mail/") == "4", "customer sidebar Mail badge == 4", f"got={sidebar_badge(body, '/list/mail/')}")
        check(sidebar_badge(body, "/list/db/") == "3", "customer sidebar DB badge == 3 (2 own + 1 own Docker)", f"got={sidebar_badge(body, '/list/db/')}")
        check(sidebar_badge(body, "/list/cron/") == "5", "customer sidebar Cron badge == 5", f"got={sidebar_badge(body, '/list/cron/')}")
        check(sidebar_badge(body, "/list/backup/") == "2/3", "customer sidebar Backups badge == 2/3", f"got={sidebar_badge(body, '/list/backup/')}")
        body_txt = html.unescape(body)
        check("100.00 mb" in body_txt and "250.00 mb" in body_txt,
              "customer sidebar footer shows own disk (100 mb) & bandwidth (250 mb)")
        check('href="/list/cloud-backup/"' in p.request("GET", "/list/backup/")[2],
              "backup list exposes isolated Cloud Backup button for customer")
        p.reset_log()
        status, _, cb_body = p.request("GET", "/list/cloud-backup/")
        cb_calls = p.called("v-backup-cloud-sync")
        check(status == 200 and cb_calls and all(c[1] == "musteri" for c in cb_calls),
              "customer /list/cloud-backup/ is strictly scoped to own username (never all/admin)",
              f"status={status} calls={cb_calls}")
        check("Google Drive" in cb_body and "rclone authorize" in cb_body,
              "cloud-backup UI renders Google Drive option and setup guide")
        check(p.request("GET", "/list/stats/")[0] == 200,
              "customer with empty stats.log gets HTTP 200 on /list/stats/")

        # Admin global /list/cloud-backup/ uses 'all' scope
        p.login("admin", "admin")
        p.reset_log()
        status, _, _ = p.request("GET", "/list/cloud-backup/")
        cb_calls = p.called("v-backup-cloud-sync")
        check(status == 200 and cb_calls and all(c[1] == "all" for c in cb_calls),
              "admin global /list/cloud-backup/ uses server-wide 'all' scope",
              f"status={status} calls={cb_calls}")

        # 3) Admin impersonating customer sees customer's counts and hides admin sections
        p.login("admin", "admin", look="musteri")
        status, _, body = p.request("GET", "/list/web/")
        check(sidebar_badge(body, "/list/web/") == "3", "impersonated sidebar Web badge == 3", f"got={sidebar_badge(body, '/list/web/')}")
        check(sidebar_badge(body, "/list/db/") == "3", "impersonated sidebar DB badge == 3 (no foreign Docker DB)", f"got={sidebar_badge(body, '/list/db/')}")
        check('href="/list/docker/"' not in body and 'href="/list/api/"' not in body and 'href="/list/demo/"' not in body,
              "impersonated sidebar hides admin-only Infrastructure/Manage/Demo items")

        # 4) Suspended customer footer role pill is Read-only (never Admin) & cannot mutate cloud backup
        p.login("askida", "user")
        status, _, body = p.request("GET", "/list/web/")
        check('<span class="nx-user-role">Admin</span>' not in body,
              "suspended customer is never labeled Admin in sidebar footer")
        p.reset_log()
        p.request("POST", "/list/cloud-backup/", {"token": TOKEN, "save_settings": "1", "provider": "gdrive"})
        p.request("GET", "/list/cloud-backup/?sync_now=1&token=" + TOKEN)
        p.request("GET", "/list/cloud-backup/?restore_file=askida.2026-12-15.tar&token=" + TOKEN)
        check(not p.called("v-backup-cloud-sync"),
              "suspended (read-only) customer cannot save/sync/restore cloud backup",
              f"calls={p.called('v-backup-cloud-sync')}")

        # --- Customer Deploy (/list/deploy/) & Webhook (/webhook/deploy/) ---
        fx_dp = fixtures()
        fx_dp["deploy"] = {
            "musteri:musteri.example": {
                "conf": {"REPO": "https://github.com/acme/site", "BRANCH": "main", "APP_TYPE": "node"},
                "status": {"state": "live", "step": "done", "release": "20261222120000",
                           "commit": "abc1234", "message": "Initial", "trigger": "panel",
                           "started": 1700000000, "finished": 1700000010, "type": "node",
                           "error": "", "live_release": "20261222120000"},
                "releases": [
                    {"id": "20261222120000", "live": True, "commit": "abc1234"},
                    {"id": "20261221110000", "live": False, "commit": "def5678"},
                ],
                "HAS_TOKEN": True,
                "WEBHOOK_SECRET": "whsec_demo_12345",
            },
        }
        fx_dp["domain_env"] = {
            "musteri:musteri.example": {
                "API_SECRET": {"KEY": "API_SECRET", "MASKED": "••••••", "EXISTS": "yes"},
            },
        }
        fx_dp["webhook_accept"] = ["musteri.example"]
        p.write_fixtures(fx_dp)

        # Customer opens own deploy list & single domain deploy page
        p.login("musteri", "user")
        status, _, list_body = p.request("GET", "/list/deploy/")
        list_txt = html.unescape(list_body)
        check(status == 200 and "musteri.example" in list_txt,
              "customer can open /list/deploy/ domain list", f"status={status}")
        check('href="/list/deploy/"' in list_txt,
              "menu: customer sees Deploy (/list/deploy/) link")

        status, _, dp_body = p.request("GET", "/list/deploy/?domain=musteri.example")
        dp_txt = html.unescape(dp_body)
        check(status == 200 and "https://github.com/acme/site" in dp_txt,
              "customer can open /list/deploy/?domain=musteri.example", f"status={status}")
        check("/webhook/deploy/?domain=musteri.example" in dp_txt,
              "deploy page shows /webhook/deploy/ URL")
        check('<option value="docker"' not in dp_txt,
              "deploy page hides docker app_type when CUSTOMER_DOCKER is not yes")

        # Entry points: list/web row action & edit/web customer redirect hint (no deploy.php)
        _, _, web_list_body = p.request("GET", "/list/web/")
        check('/list/deploy/?domain=musteri.example' in html.unescape(web_list_body),
              "web list row includes Deploy link for customer")
        _, _, edit_web_body = p.request("GET", "/edit/web/?domain=musteri.example")
        edit_web_txt = html.unescape(edit_web_body)
        check('/list/deploy/?domain=musteri.example' in edit_web_txt and "deploy.php" not in edit_web_txt,
              "edit web replaces customer deploy.php hint with link to /list/deploy/")

        # /add/web/ removes app preset & redirects to /list/deploy/?domain=X on success
        _, _, add_web_body = p.request("GET", "/add/web/")
        check("v_app_preset" not in add_web_body,
              "add web form no longer renders ignored application preset")
        status, loc, _ = p.request("POST", "/add/web/", {
            "token": TOKEN, "ok": "Add", "v_domain": "yeni.example", "v_ip": "192.0.2.10",
        })
        check(status in (301, 302, 303) and "/list/deploy/?domain=yeni.example" in loc,
              "add web redirects to /list/deploy/?domain=X after success", f"status={status} loc={loc}")

        # Customer cannot view or mutate another user's domain (including via user=)
        deploy_mut_cmds = {
            "v-save-web-domain-deploy", "v-schedule-web-domain-deploy",
            "v-rollback-web-domain-release", "v-delete-web-domain-deploy",
            "v-add-letsencrypt-domain", "v-set-web-domain-env", "v-delete-web-domain-env",
        }
        p.reset_log()
        status, loc, _ = p.request("GET", "/list/deploy/?domain=baskasi.example")
        check(status in (301, 302, 303) and "/list/deploy/" in loc,
              "deploy: foreign domain GET redirects", f"status={status} loc={loc}")
        status, loc, _ = p.request("GET", "/list/deploy/?domain=baskasi.example&user=baskasi")
        check(status in (301, 302, 303) and "/list/deploy/" in loc,
              "deploy: foreign domain GET with user=baskasi redirects", f"status={status} loc={loc}")
        status, _, _ = p.request("GET", "/list/deploy/?domain=baskasi.example&user=baskasi&ajax=status")
        check(status == 403, "deploy: foreign domain AJAX status returns 403", f"status={status}")
        for post_data in (
            {"token": TOKEN, "deploy_action": "save_and_deploy", "repo": "https://github.com/a/b", "branch": "main", "app_type": "auto"},
            {"token": TOKEN, "deploy_action": "redeploy"},
            {"token": TOKEN, "deploy_action": "rollback", "release": "20261221110000"},
            {"token": TOKEN, "deploy_action": "issue_ssl"},
            {"token": TOKEN, "deploy_action": "env_set", "env_key": "FOO", "env_value": "bar"},
            {"token": TOKEN, "deploy_action": "env_delete", "env_key": "FOO"},
            {"token": TOKEN, "deploy_action": "disconnect"},
        ):
            p.request("POST", "/list/deploy/?domain=baskasi.example&user=baskasi", post_data)
        touched = sorted({c[0] for c in p.calls()} & (deploy_mut_cmds | {"v-list-web-domain-deploy", "v-list-web-domain-env"}))
        check(not touched, "deploy: customer cannot touch foreign domain even with user=", f"called={touched}")

        # CSRF enforced on every deploy POST action
        p.reset_log()
        for post_data in (
            {"token": "badtoken", "deploy_action": "save_deploy", "repo": "https://github.com/a/b", "branch": "main", "app_type": "auto"},
            {"token": "badtoken", "deploy_action": "save_and_deploy", "repo": "https://github.com/a/b", "branch": "main", "app_type": "auto"},
            {"token": "badtoken", "deploy_action": "redeploy"},
            {"token": "badtoken", "deploy_action": "rollback", "release": "20261221110000"},
            {"token": "badtoken", "deploy_action": "issue_ssl"},
            {"token": "badtoken", "deploy_action": "env_set", "env_key": "FOO", "env_value": "bar"},
            {"token": "badtoken", "deploy_action": "env_bulk", "env_bulk_text": "FOO=bar"},
            {"token": "badtoken", "deploy_action": "env_delete", "env_key": "API_SECRET"},
            {"token": "badtoken", "deploy_action": "disconnect"},
        ):
            st_csrf, loc_csrf, _ = p.request("POST", "/list/deploy/?domain=musteri.example", post_data)
            check(st_csrf in (301, 302, 303) and "/login" in loc_csrf,
                  f"deploy CSRF enforced on {post_data['deploy_action']}",
                  f"status={st_csrf} loc={loc_csrf}")
        csrf_mut = sorted({c[0] for c in p.calls()} & deploy_mut_cmds)
        check(not csrf_mut, "deploy: no mutating command runs on bad CSRF", f"called={csrf_mut}")

        # Token & env values never appear in recorded argv or rendered HTML (sent on stdin only)
        secret_pat = "ghp_SUPER_SECRET_PAT_987654"
        secret_env = "ENV_SUPER_SECRET_VAL_54321"
        secret_bulk = "BULK_SECRET_VAL_998877"
        p.reset_log()
        p.request("POST", "/list/deploy/?domain=musteri.example", {
            "token": TOKEN, "deploy_action": "save_and_deploy",
            "repo": "https://github.com/acme/site", "branch": "main",
            "git_token": secret_pat, "app_type": "node",
        })
        p.request("POST", "/list/deploy/?domain=musteri.example", {
            "token": TOKEN, "deploy_action": "env_set",
            "env_key": "API_SECRET", "env_value": secret_env,
        })
        p.request("POST", "/list/deploy/?domain=musteri.example", {
            "token": TOKEN, "deploy_action": "env_bulk",
            "env_bulk_text": f"STRIPE_KEY={secret_bulk}\n",
        })
        all_argv_blob = json.dumps(p.calls())
        stdin_records = p.stdin_calls()
        _, _, dp_html_after = p.request("GET", "/list/deploy/?domain=musteri.example")
        dp_html_unesc = html.unescape(dp_html_after)
        check(bool(p.called("v-save-web-domain-deploy")) and bool(p.called("v-schedule-web-domain-deploy")),
              "deploy save_and_deploy runs save then schedule")
        check(secret_pat not in all_argv_blob and secret_pat not in dp_html_after and secret_pat not in dp_html_unesc,
              "deploy: GitHub token never appears in argv or HTML")
        check(any(r["cmd"] == "v-save-web-domain-deploy" and secret_pat in r["stdin"] for r in stdin_records),
              "deploy: GitHub token passed to v-save-web-domain-deploy on stdin")
        env_calls = p.called("v-set-web-domain-env")
        check(len(env_calls) == 2 and all(c[-1] == "-" for c in env_calls),
              "deploy: v-set-web-domain-env called with '-' stdin sentinel", f"calls={env_calls}")
        check(secret_env not in all_argv_blob and secret_bulk not in all_argv_blob
              and secret_env not in dp_html_after and secret_env not in dp_html_unesc
              and secret_bulk not in dp_html_after and secret_bulk not in dp_html_unesc,
              "deploy: env values never appear in argv or HTML")
        check(any(r["cmd"] == "v-set-web-domain-env" and secret_env in r["stdin"] for r in stdin_records)
              and any(r["cmd"] == "v-set-web-domain-env" and secret_bulk in r["stdin"] for r in stdin_records),
              "deploy: env values passed to v-set-web-domain-env on stdin")

        # Docker app_type refused server-side when CUSTOMER_DOCKER != yes
        p.reset_log()
        p.request("POST", "/list/deploy/?domain=musteri.example", {
            "token": TOKEN, "deploy_action": "save_and_deploy",
            "repo": "https://github.com/acme/docker-app", "branch": "main", "app_type": "docker",
        })
        check(not p.called("v-save-web-domain-deploy") and not p.called("v-schedule-web-domain-deploy"),
              "deploy: docker app_type refused server-side when CUSTOMER_DOCKER is not yes")

        # Docker app_type allowed when CUSTOMER_DOCKER == yes
        fx_dk = dict(fx_dp)
        fx_dk["config"] = dict(fx_dp["config"], CUSTOMER_DOCKER="yes")
        p.write_fixtures(fx_dk)
        p.login("musteri", "user")
        _, _, dp_dk_body = p.request("GET", "/list/deploy/?domain=musteri.example")
        check('<option value="docker"' in dp_dk_body,
              "deploy page offers docker app_type when CUSTOMER_DOCKER is yes")
        p.reset_log()
        p.request("POST", "/list/deploy/?domain=musteri.example", {
            "token": TOKEN, "deploy_action": "save_deploy",
            "repo": "https://github.com/acme/docker-app", "branch": "main", "app_type": "docker",
        })
        check(bool(p.called("v-save-web-domain-deploy")),
              "deploy: docker app_type accepted when CUSTOMER_DOCKER is yes")

        # Suspended customer cannot mutate on /list/deploy/
        p.login("askida", "user")
        p.reset_log()
        p.request("POST", "/list/deploy/?domain=askida.example", {
            "token": TOKEN, "deploy_action": "redeploy",
        })
        check(not p.called("v-schedule-web-domain-deploy"),
              "suspended (read-only) customer cannot trigger deploy actions")

        # Webhook endpoint (/webhook/deploy/): method, headers, body limit, stdin & 202/403
        p.reset_log()
        good_sig = "sha256=" + ("a" * 64)
        good_del = "12345678-1234-1234-1234-1234567890ab"
        st_get, _, _ = p.request_raw("GET", "/webhook/deploy/?domain=musteri.example")
        check(st_get == 405 and not p.called("v-check-web-domain-webhook"),
              "webhook/deploy refuses GET with 405", f"status={st_get}")
        for desc, path, hdrs, body in (
            ("missing signature", "/webhook/deploy/?domain=musteri.example",
             {"X-GitHub-Delivery": good_del}, '{"ref":"refs/heads/main"}'),
            ("malformed signature", "/webhook/deploy/?domain=musteri.example",
             {"X-Hub-Signature-256": "sha256=nothex", "X-GitHub-Delivery": good_del}, '{"ref":"refs/heads/main"}'),
            ("malformed delivery", "/webhook/deploy/?domain=musteri.example",
             {"X-Hub-Signature-256": good_sig, "X-GitHub-Delivery": "bad!"}, '{"ref":"refs/heads/main"}'),
            ("malformed domain", "/webhook/deploy/?domain=../etc/passwd",
             {"X-Hub-Signature-256": good_sig, "X-GitHub-Delivery": good_del}, '{"ref":"refs/heads/main"}'),
        ):
            st_bad, _, _ = p.request_raw("POST", path, body=body, extra_headers=hdrs)
            check(st_bad == 403, f"webhook/deploy rejects {desc} with 403", f"status={st_bad}")
        check(not p.called("v-check-web-domain-webhook"),
              "webhook/deploy does not invoke CLI on malformed headers/domain")

        p.reset_log()
        payload_ok = '{"ref":"refs/heads/main","after":"abc1234"}'
        st_ok, _, body_ok = p.request_raw(
            "POST", "/webhook/deploy/?domain=musteri.example",
            body=payload_ok,
            extra_headers={"X-Hub-Signature-256": good_sig, "X-GitHub-Delivery": good_del},
        )
        check(st_ok == 202 and '"accepted"' in body_ok,
              "webhook/deploy returns 202 JSON on verified delivery", f"status={st_ok} body={body_ok}")
        check(any(r["cmd"] == "v-check-web-domain-webhook" and r["stdin"] == payload_ok for r in p.stdin_calls()),
              "webhook/deploy passes raw payload on stdin to v-check-web-domain-webhook")

        st_unk, _, body_unk = p.request_raw(
            "POST", "/webhook/deploy/?domain=nonexistent.example",
            body=payload_ok,
            extra_headers={"X-Hub-Signature-256": good_sig, "X-GitHub-Delivery": good_del},
        )
        check(st_unk == 403 and "nonexistent" not in body_unk,
              "webhook/deploy returns generic 403 JSON without revealing domain existence",
              f"status={st_unk} body={body_unk}")
    finally:
        p.close()


# ---------------------------------------------------------------------------
# Part 2: root-side scripts vs. planted symlinks (root only)
# ---------------------------------------------------------------------------

def run_script_tests():
    print("\n[2] Root-side scripts vs. customer-planted symlinks")
    if os.geteuid() != 0 or not shutil.which("setpriv") or not shutil.which("useradd"):
        print("  SKIP  needs root + setpriv/useradd (run inside a disposable container)")
        return
    uname = "nxauthz"
    try:
        pwd.getpwnam(uname)
    except KeyError:
        subprocess.run(["useradd", "-M", "-s", "/usr/sbin/nologin", uname], check=True)
    tmp = tempfile.mkdtemp(prefix="nx-scripts-")
    os.chmod(tmp, 0o755)
    try:
        hestia = os.path.join(tmp, "hestia")
        homedir = os.path.join(tmp, "home")
        os.makedirs(os.path.join(hestia, "conf"))
        os.makedirs(os.path.join(hestia, "data", "users", uname))
        os.makedirs(os.path.join(hestia, "log"))
        shutil.copytree(os.path.join(REPO, "func"), os.path.join(hestia, "func"))
        with open(os.path.join(hestia, "conf", "hestia.conf"), "w") as fh:
            fh.write("WEB_SYSTEM='nginx'\n")
        conf = os.path.join(tmp, "hestia.etc.conf")
        with open(conf, "w") as fh:
            fh.write(f"HESTIA='{hestia}'\n")
        udata = os.path.join(hestia, "data", "users", uname)
        open(os.path.join(udata, "user.conf"), "w").write("SUSPENDED='no'\n")
        open(os.path.join(udata, "web.conf"), "w").write("DOMAIN='site.example' SUSPENDED='no'\n")
        pw = pwd.getpwnam(uname)
        dom = os.path.join(homedir, uname, "web", "site.example")
        docroot = os.path.join(dom, "public_html")
        os.makedirs(os.path.join(dom, "logs"))
        os.makedirs(docroot)
        for d in (os.path.join(homedir, uname), os.path.join(homedir, uname, "web"), dom,
                  docroot, os.path.join(dom, "logs")):
            os.chown(d, pw.pw_uid, pw.pw_gid)
        os.chmod(homedir, 0o755)

        secret = os.path.join(tmp, "root-secret")
        with open(secret, "w") as fh:
            fh.write("ROOT_ONLY_SECRET=topsecret\n")
        os.chown(secret, 0, 0)
        os.chmod(secret, 0o600)

        def script(name):
            src = open(os.path.join(REPO, "bin", name)).read().lstrip("﻿")
            src = src.replace("/etc/hestiacp/hestia.conf", conf)
            path = os.path.join(tmp, name)
            open(path, "w").write(src)
            os.chmod(path, 0o755)
            return path

        def run(name, *args):
            env = dict(os.environ, HESTIA=hestia)
            return subprocess.run(["bash", script(name), *args], env=env,
                                  capture_output=True, text=True, timeout=60)

        # Make HOMEDIR stick even though func/main.sh sets it.
        main_sh = os.path.join(hestia, "func", "main.sh")
        txt = open(main_sh).read()
        txt = re.sub(r"^HOMEDIR=.*$", f"HOMEDIR='{homedir}'", txt, flags=re.M)
        if f"HOMEDIR='{homedir}'" not in txt:
            txt = f"HOMEDIR='{homedir}'\n" + txt
        open(main_sh, "w").write(txt)

        def secret_intact():
            st = os.stat(secret)
            return st.st_uid == 0 and (st.st_mode & 0o777) == 0o600 and \
                open(secret).read() == "ROOT_ONLY_SECRET=topsecret\n"

        env_path = os.path.join(docroot, ".env")

        # v-set-web-domain-env: planted .env -> root file
        os.symlink(secret, env_path)
        r = run("v-set-web-domain-env", uname, "site.example", "APP_KEY", "value")
        check(secret_intact(), "v-set-web-domain-env does not chown/chmod/rewrite a symlink target",
              r.stdout + r.stderr)
        check(not os.path.islink(env_path) and "APP_KEY=\"value\"" in open(env_path).read()
              and "topsecret" not in open(env_path).read(),
              "v-set-web-domain-env writes the user's own .env without leaking the target")

        # v-list-web-domain-env must not reveal keys of a root file
        os.unlink(env_path)
        os.symlink(secret, env_path)
        r = run("v-list-web-domain-env", uname, "site.example", "json")
        check("ROOT_ONLY_SECRET" not in r.stdout, "v-list-web-domain-env does not read a root file",
              r.stdout[:200])

        # v-delete-web-domain-env
        r = run("v-delete-web-domain-env", uname, "site.example", "ROOT_ONLY_SECRET")
        check(secret_intact(), "v-delete-web-domain-env leaves the symlink target alone",
              r.stdout + r.stderr)
        if os.path.lexists(env_path):
            os.unlink(env_path)

        # v-stream-domain-logs: php-error.log -> root file
        os.symlink(secret, os.path.join(dom, "logs", "php-error.log"))
        r = run("v-stream-domain-logs", uname, "site.example", "php-error", "50", "no", "text")
        check("topsecret" not in r.stdout, "v-stream-domain-logs does not read a symlinked log as root",
              r.stdout[:200])

        # DB Studio: customer SQL must not run with the MySQL root account
        fakebin = os.path.join(tmp, "fakebin")
        os.makedirs(fakebin)
        mysql_log = os.path.join(tmp, "mysql.log")
        with open(os.path.join(fakebin, "mysql"), "w") as fh:
            fh.write("#!/bin/bash\nprintf '%s\\n' \"$*\" >> " + mysql_log + "\necho 'c'\necho '1'\n")
        os.chmod(os.path.join(fakebin, "mysql"), 0o755)
        open(os.path.join(udata, "db.conf"), "w").write("DB='nxauthz_db' TYPE='mysql'\n")
        env = dict(os.environ, HESTIA=hestia, PATH=fakebin + ":" + os.environ["PATH"])
        r = subprocess.run(["bash", script("v-explore-sys-database"), uname, "nxauthz_db", "",
                            "SELECT * FROM other_db.wp_users"], env=env, capture_output=True,
                           text=True, timeout=60)
        calls = open(mysql_log).read().splitlines() if os.path.exists(mysql_log) else []
        query_calls = [c for c in calls if "other_db.wp_users" in c]
        check(query_calls and all("/root/.my.cnf" not in c for c in query_calls),
              "DB Studio custom SQL never runs as MySQL root", "\n".join(calls)[-600:])
        check(any("GRANT SELECT, SHOW VIEW ON `nxauthz_db`.*" in c for c in calls)
              and any("DROP USER IF EXISTS" in c for c in calls),
              "DB Studio uses a throw-away account limited to the own database")
        r = subprocess.run(["bash", script("v-explore-sys-database"), uname, "baskasi_db", "",
                            "SELECT 1"], env=env, capture_output=True, text=True, timeout=60)
        check("Only your own databases" in r.stdout, "DB Studio refuses another tenant's database")

        # v-apply-mysql-index: foreign database is refused before any SQL
        open(mysql_log, "w").close()
        r = subprocess.run(["bash", script("v-apply-mysql-index"), uname, "baskasi_db",
                            "CREATE INDEX i ON t (c);"], env=env, capture_output=True, text=True,
                           timeout=60)
        check(r.returncode != 0 and not open(mysql_log).read(),
              "v-apply-mysql-index refuses a database the user does not own", r.stderr[-300:])

        # Symlinked docroot is refused
        shutil.rmtree(docroot)
        os.symlink(tmp, docroot)
        r = run("v-set-web-domain-env", uname, "site.example", "K", "v")
        check(r.returncode != 0 and secret_intact(),
              "env scripts refuse a docroot that is a symlink", r.stdout + r.stderr)
        for name, args in (("v-update-web-domain-git", ()),
                           ("v-add-web-domain-git", ("https://github.com/o/r.git", "main"))):
            r = run(name, uname, "site.example", *args)
            check(r.returncode != 0 and "unsafe path" in (r.stdout + r.stderr),
                  f"{name} refuses a symlinked docroot", (r.stdout + r.stderr)[-300:])
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


def main():
    if not shutil.which("php"):
        print("php not found")
        return 1
    run_php_tests()
    run_script_tests()
    print(f"\n{PASSED} passed, {len(FAILED)} failed")
    for name, details in FAILED:
        print(f"  - {name}: {details}")
    return 1 if FAILED else 0


if __name__ == "__main__":
    sys.exit(main())
