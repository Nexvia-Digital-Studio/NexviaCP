#!/usr/bin/env python3
"""Read-only overview of what runs on this server, for people and coding agents.

usage: nexvia-sys-map.py map [text|json]
       nexvia-sys-map.py check DOMAIN
"""
import base64
import concurrent.futures
import datetime
import glob
import importlib.util
import json
import os
import re
import socket
import ssl
import subprocess
import sys

HESTIA = os.environ.get("HESTIA", "/usr/local/hestia")
HOMEDIR = os.environ.get("HOMEDIR", "/home")
DATA = os.path.join(HESTIA, "data")

spec = importlib.util.spec_from_file_location("nexvia_deploy", os.path.join(HESTIA, "lib/nexvia_deploy.py"))
deploy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(deploy)


def read(path):
    try:
        with open(path, errors="replace") as handle:
            return handle.read()
    except OSError:
        return ""


def pairs(text):
    return dict(re.findall(r"([A-Z][A-Z0-9_]*)='([^']*)'", text))


def rows(name):
    """(user, record) for every line of data/users/*/NAME."""
    for path in sorted(glob.glob(f"{DATA}/users/*/{name}")):
        for line in read(path).splitlines():
            record = pairs(line)
            if record.get("DOMAIN"):
                yield path.split("/")[-2], record


def run(*command, timeout=20):
    try:
        done = subprocess.run(command, capture_output=True, text=True, timeout=timeout, check=False)
        return done.returncode, done.stdout.strip()
    except (OSError, subprocess.TimeoutExpired):
        return 1, ""


def repo_name(url):
    return re.sub(r"\.git$", "", url.rstrip("/")).split("/")[-1]


def repo_path(url):
    """owner/name, without any credentials the URL may carry."""
    return "/".join(re.sub(r"\.git$", "", url.rstrip("/")).split("/")[-2:])


def last_pushes():
    """{repository: time of the last webhook call}"""
    found = {}
    for name in ("github-webhook.log.1", "github-webhook.log"):
        for when, repo in re.findall(r"\[([-\d]+ [:\d]+)\] Invoked \(Target: ([^)]+)\)", read(f"/var/log/hestia/{name}")):
            found[repo] = when
    return found


def commit_of(user, domain):
    code, out = run("runuser", "-u", user, "--", "git", "-C", f"{HOMEDIR}/{user}/web/{domain}/public_html",
                    "log", "-1", "--format=%h %cd", "--date=short")
    return out if code == 0 else ""


def inventory():
    pushes = last_pushes()
    apps, app_of = [], {}
    for path in sorted(glob.glob(f"{DATA}/docker-apps/*/app.conf")):
        app = pairs(read(path))
        name = app.get("APP") or path.split("/")[-2]
        domains = []
        for item in app.get("DOMAINS", "").replace(",", " ").split():
            owner, _, rest = item.partition("@")
            domain, _, service = rest.partition(":")
            domains.append(domain)
            app_of[domain] = (name, service)
        apps.append({"app": name, "repo": repo_path(app.get("REPO", "")), "branch": app.get("BRANCH", ""),
                     "state": app.get("STATE", ""), "compose": app.get("COMPOSE_FILE", ""), "domains": domains,
                     "last_push": pushes.get(repo_name(app.get("REPO", "")), "")})
    sites = []
    for user, web in rows("web.conf"):
        domain = web["DOMAIN"]
        site = {"domain": domain, "user": user, "type": "dosya", "repo": "", "branch": "", "commit": "",
                "template": web.get("PROXY") if web.get("PROXY") not in ("", None, "default") else web.get("TPL", ""),
                "backend": web.get("BACKEND", ""), "ssl": web.get("SSL", "no"), "aliases": web.get("ALIAS", ""),
                "suspended": web.get("SUSPENDED", "no")}
        settings = pairs(read(f"{DATA}/users/{user}/deploy/{domain}/deploy.conf"))
        url = settings.get("REPO") or web.get("GIT_REPO", "")
        if domain in app_of:
            app = next(a for a in apps if a["app"] == app_of[domain][0])
            site.update(type=f"docker:{app['app']} ({app_of[domain][1]})", repo=app["repo"], branch=app["branch"],
                        last_push=app["last_push"])
        elif url:
            site.update(type="yayınla" if settings.get("REPO") else "git", repo=repo_path(url),
                        branch=settings.get("BRANCH") or web.get("GIT_BRANCH", ""), last_push=pushes.get(repo_name(url), ""))
            site["commit"] = commit_of(user, domain)
        sites.append(site)
    mails = [{"domain": m["DOMAIN"], "user": u, "accounts": m.get("ACCOUNTS", "0"), "ssl": m.get("SSL", "no")}
             for u, m in rows("mail.conf")]
    demos = []
    for path in sorted(glob.glob(f"{DATA}/users/*/demo-sites/*.conf")):
        demo = pairs(read(path))
        demos.append({"name": demo.get("NAME", ""), "user": path.split("/")[-3], "repo": demo.get("REPO", ""),
                      "branch": demo.get("BRANCH", ""), "state": demo.get("STATE", "")})
    host = run("hostname", "-f")[1] or socket.getfqdn()
    port = pairs(read(f"{HESTIA}/conf/hestia.conf")).get("BACKEND_PORT", "8083")
    return {"panel": f"https://{host}:{port}", "ips": deploy.server_ips(), "webhook": f"https://{host}/webhook/github/",
            "sites": sites, "docker_apps": apps, "mail_domains": mails, "demo_sites": demos}


def table(head, lines):
    lines = [head] + [[str(c) for c in line] for line in lines]
    width = [max(len(line[i]) for line in lines) for i in range(len(head))]
    for line in lines:
        print("  ".join(cell.ljust(width[i]) for i, cell in enumerate(line)).rstrip())


def show_map(form):
    data = inventory()
    if form == "json":
        print(json.dumps(data, ensure_ascii=False, indent=2))
        return
    print(f"Panel: {data['panel']}   IP: {', '.join(data['ips'])}   GitHub webhook: {data['webhook']}\n\nSİTELER")
    table(["DOMAIN", "KULLANICI", "TÜR", "REPO@DAL", "SUNUCUDAKİ COMMIT", "SON WEBHOOK", "ŞABLON/PHP", "SSL"],
          [[s["domain"], s["user"], s["type"], f"{s['repo']}@{s['branch']}" if s["repo"] else "-", s["commit"] or "-",
            s.get("last_push") or ("HİÇ" if s["repo"] else "-"), f"{s['template']}/{s['backend']}",
            s["ssl"] + (" ASKIDA" if s["suspended"] == "yes" else "")] for s in data["sites"]])
    if data["docker_apps"]:
        print("\nDOCKER UYGULAMALARI (yalnızca yönetici)")
        table(["UYGULAMA", "REPO@DAL", "DURUM", "COMPOSE", "SON WEBHOOK", "DOMAINLER"],
              [[a["app"], f"{a['repo']}@{a['branch']}", a["state"], a["compose"], a["last_push"] or "HİÇ", " ".join(a["domains"])]
               for a in data["docker_apps"]])
    if data["mail_domains"]:
        print("\nMAİL")
        table(["DOMAIN", "KULLANICI", "HESAP", "SSL"],
              [[m["domain"], m["user"], m["accounts"], m["ssl"]] for m in data["mail_domains"]])
    if data["demo_sites"]:
        print("\nDEMO SİTELER")
        table(["AD", "KULLANICI", "REPO@DAL", "DURUM"],
              [[d["name"], d["user"], f"{d['repo']}@{d['branch']}", d["state"]] for d in data["demo_sites"]])
    print("\nTek bir domainin sağlığı: nexvia kontrol DOMAIN")


# -- check -----------------------------------------------------------------

def http(url, ip=None):
    command = ["curl", "-sk", "-o", "/dev/null", "-m", "15", "-w", "%{http_code} %{redirect_url}", url]
    if ip:
        host = url.split("/")[2]
        port = 443 if url.startswith("https") else 80
        command[1:1] = ["--resolve", f"{host}:{port}:{ip}"]
    return run(*command)[1].strip() or "000"


def certificate(name, ip, port=443):
    """(days left, None) or (None, reason) of the certificate IP serves for NAME."""
    context = ssl.create_default_context()
    try:
        with socket.create_connection((ip, port), 8) as raw, context.wrap_socket(raw, server_hostname=name) as tls:
            return int((ssl.cert_time_to_seconds(tls.getpeercert()["notAfter"])
                        - datetime.datetime.now().timestamp()) / 86400), None
    except (OSError, ValueError) as error:
        return None, getattr(error, "verify_message", "") or str(error)


def dig(kind, name):
    return [line for line in run("dig", "+short", "+time=3", "+tries=2", "@1.1.1.1", kind, name)[1].splitlines() if line]


def check(domain):
    domain = domain.lower().strip(".")
    problems = 0

    def say(good, what, fix=""):
        nonlocal problems
        problems += good is False
        print({True: "TAMAM ", False: "EKSİK ", None: "BİLGİ "}[good] + what + (f"\n       → {fix}" if fix and not good else ""))

    data = inventory()
    ips = data["ips"]
    ip = ips[0] if ips else "127.0.0.1"
    site = next((s for s in data["sites"] if domain == s["domain"] or domain in s["aliases"].split(",")), None)
    mail = next((m for m in data["mail_domains"] if m["domain"] == domain), None)
    if not site and not mail:
        say(False, f"{domain} bu panelde yok", f"nexvia v-add-web-domain KULLANICI {domain}")

    with concurrent.futures.ThreadPoolExecutor(8) as pool:
        zone = pool.submit(run, f"{HESTIA}/bin/v-check-remote-dns-domain-cloudflare", domain, "json", timeout=40)
        names = [domain] if site else []
        names += [a for a in (site["aliases"].split(",") if site else []) if a and "*" not in a and a != domain]
        states = {n: pool.submit(deploy.dns_state, n) for n in names + ([f"mail.{domain}", f"webmail.{domain}"] if mail else [])}
        try:
            zone = json.loads(zone.result()[1])
        except ValueError:
            zone = {}
        states = {n: s.result() for n, s in states.items()}

    # DNS
    if zone.get("success"):
        active = zone.get("zone_status", zone.get("status")) == "active"
        wanted = zone.get("assigned_nameservers") or zone.get("assigned_ns") or []
        say(active, "Cloudflare zone " + ("active" if active else "henüz active değil"),
            "Domain firmasında (registrar) nameserver'ları şunlarla değiştirin: "
            + (", ".join(wanted) if isinstance(wanted, list) else str(wanted)) + "  Bunu yalnızca domain sahibi yapabilir.")
    else:
        say(None, f"{domain} için bu hesapta Cloudflare zone yok (DNS başka yerde yönetiliyor olabilir)")
    for name, (state, found) in states.items():
        fix = f"A kaydı {name} → {ip}"
        if zone.get("success"):
            root = f"nexvia v-add-remote-dns-host-cloudflare {name}"
            if site and name != site["domain"]:
                root = f"nexvia v-add-remote-dns-alias-cloudflare {site['domain']} {name}"
            fix = f"nexvia v-add-remote-dns-mail-cloudflare {mail['user']} {domain}" if mail and name not in names else root
        if state == "cloudflare" and name == f"mail.{domain}":
            say(False, f"DNS {name} Cloudflare proxy'sinde (turuncu); mail portları çalışmaz", "Cloudflare'de kaydı 'DNS only' yapın")
        else:
            say(state in ("here", "cloudflare"), f"DNS {name}: " + {"here": "bu sunucu", "cloudflare": "Cloudflare üzerinden",
                "elsewhere": "BAŞKA sunucu " + ",".join(found), "none": "kayıt yok"}[state], fix)

    # Web
    if site:
        say(None, f"Kullanıcı {site['user']}, tür {site['type']}, şablon {site['template']}/{site['backend']}")
        say(site["suspended"] != "yes", "Site askıda değil" if site["suspended"] != "yes" else "Site ASKIDA",
            f"nexvia v-unsuspend-web-domain {site['user']} {site['domain']}")
        main = site["domain"]
        if site["ssl"] == "yes":
            days, reason = certificate(main, ip)
            say(days is not None and days > 7, f"SSL {main}: " + (f"{days} gün geçerli" if reason is None else reason),
                f"nexvia v-add-letsencrypt-domain {site['user']} {main} '{site['aliases']}'")
        else:
            say(False, f"SSL {main}: sertifika yok", "DNS buraya gelince 5 dakikada bir otomatik denenir; hemen denemek için: "
                f"nexvia v-add-letsencrypt-domain {site['user']} {main} '{site['aliases']}'")
        scheme = "https" if site["ssl"] == "yes" else "http"
        code = http(f"{scheme}://{main}/", ip)
        say(code[:1] in "234" and code[:3] not in ("403", "404"), f"HTTP sunucuda: {code}",
            f"nexvia v-list-web-domain-errorlog {site['user']} {main}")
        if states.get(main, ("none",))[0] in ("here", "cloudflare"):
            public = http(f"https://{main}/")
            say(public[:1] in "234" and public[:3] != "404", f"HTTP dışarıdan: {public}",
                "Sunucu iyi, dışarısı kötü ise: Cloudflare SSL modu 'Full (strict)' olmalı")

    # Deploy
    if site and site["repo"]:
        say(True if site.get("last_push") else None, f"Webhook {site['repo']}: " + (f"son push {site['last_push']}" if site.get("last_push")
            else "son iki ayın kaydında push yok (webhook ekli mi?)"), f"GitHub → repo → Settings → Webhooks. Beklenen adres: {data['webhook']} (rehber, bölüm 4)")
        if site["type"] == "git":
            path = f"{HOMEDIR}/{site['user']}/web/{site['domain']}/public_html"
            local = run("runuser", "-u", site["user"], "--", "git", "-C", path, "rev-parse", "HEAD")[1]
            token = pairs(read(f"{HESTIA}/conf/hestia.conf"))
            token = token.get("GITHUB_TOKEN") or token.get("GITHUB_ORG_TOKEN")
            env = {**os.environ, "GIT_TERMINAL_PROMPT": "0"}
            if token:  # through the environment, so that it is not visible in the process list
                basic = base64.b64encode(f"x-access-token:{token}".encode()).decode()
                env.update(GIT_CONFIG_COUNT="1", GIT_CONFIG_KEY_0="http.https://github.com/.extraheader",
                           GIT_CONFIG_VALUE_0=f"Authorization: Basic {basic}")
            try:
                remote = subprocess.run(["git", "ls-remote", f"https://github.com/{site['repo']}.git", f"refs/heads/{site['branch']}"],
                                        capture_output=True, text=True, timeout=20, env=env, check=False).stdout.split()
            except subprocess.TimeoutExpired:
                remote = []
            if not remote:
                say(None, "GitHub'daki son commit okunamadı")
            else:
                say(remote[0] == local, f"Sunucudaki commit {local[:7]}, GitHub'daki {remote[0][:7]}",
                    f"nexvia v-update-web-domain-git {site['user']} {site['domain']}")

    # Mail
    if mail:
        mx, txt = dig("MX", domain), " ".join(dig("TXT", domain))
        repair = f"nexvia v-add-remote-dns-mail-cloudflare {mail['user']} {domain}"
        say(any(f"mail.{domain}." in m for m in mx), "MX: " + (", ".join(mx) or "yok"), repair)
        say("v=spf1" in txt, "SPF " + ("var" if "v=spf1" in txt else "yok"), repair)
        dkim, dmarc = dig("TXT", f"mail._domainkey.{domain}"), dig("TXT", f"_dmarc.{domain}")
        ours = re.sub(r"-----[^-]+-----|\s", "", read(f"{DATA}/users/{mail['user']}/mail/{domain}.pub"))
        same = bool(ours) and ours in re.sub(r'["\s]', "", "".join(dkim))
        say(same, "DKIM " + ("doğru" if same else "yok veya sunucudaki anahtarla aynı değil"), repair)
        say(bool(dmarc), "DMARC " + ("var" if dmarc else "yok"), repair)
        days, reason = certificate(f"mail.{domain}", ip, 993)
        say(days is not None and days > 7, f"SSL mail.{domain}: " + (f"{days} gün geçerli" if reason is None else reason),
            "DNS buraya gelince otomatik denenir; hemen denemek için: "
            f"nexvia v-add-letsencrypt-domain {mail['user']} {domain} '' yes")
        say(None, f"{mail['accounts']} posta kutusu")

    print(f"\nSONUÇ: {'sorun yok' if not problems else f'{problems} eksik var'}")
    return 1 if problems else 0


if __name__ == "__main__":
    if len(sys.argv) > 2 and sys.argv[1] == "check":
        sys.exit(check(sys.argv[2]))
    show_map(sys.argv[2] if len(sys.argv) > 2 else "text")
