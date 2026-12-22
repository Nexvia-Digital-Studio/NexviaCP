"""Input rules of the customer deploy engine (lib/nexvia_deploy.py)."""
import hashlib
import hmac
import io
import json
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
import urllib.parse
from unittest import mock

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(ROOT, "lib"))
import nexvia_deploy as engine  # noqa: E402


class Settings(unittest.TestCase):
    def reject(self, **data):
        with self.assertRaises(engine.DeployError, msg=str(data)):
            engine.clean_settings({"repo": "https://github.com/a/b", **data})

    def test_repo(self):
        for url in ("https://github.com/a/b", "github.com/a/b.git", "https://github.com/a/b/tree/main/x"):
            self.assertEqual(engine.check_repo(url), ("https://github.com/a/b.git", ""))
        self.assertEqual(engine.check_repo("https://me:t0ken@gitlab.com/g/s/p.git"),
                         ("https://gitlab.com/g/s/p.git", "t0ken"))
        for url in ("file:///etc", "http://gitlab.com/a/b", "ssh://git@github.com/a/b", "https://127.0.0.1/a/b",
                    "https://localhost/a", "ext::sh -c id", "--upload-pack=id", "https://x.com/a b", "https://x.com/a?b"):
            with self.assertRaises(engine.DeployError, msg=url):
                engine.check_repo(url)

    def test_persist(self):
        self.assertEqual(engine.check_persist(" uploads, /data/app.db ,,uploads"), "data/app.db,uploads")
        for text in ("../x", "a/../../b", ".git/hooks", "node_modules", "a, a/b", "x y", ",".join("abcdefghijk")):
            with self.assertRaises(engine.DeployError, msg=text):
                engine.check_persist(text)

    def test_env_merge(self):
        text = engine.merge_env("A=own\n", "A=repo\nB=2\n# C=3\nexport D='x y'\n")
        self.assertEqual(engine.parse_env(text), {"A": "own", "B": "2", "D": "x y"})
        self.assertEqual(engine.merge_env("", ""), "")
        text = engine.set_env("A=1\nAB=2\n# note\n", A="9", C="3")
        self.assertEqual(text, "AB=2\n# note\nA=9\nC=3\n")

    def test_ports_are_never_shared(self):
        with tempfile.TemporaryDirectory() as tmp:
            engine_home, engine.HESTIA = engine.HESTIA, tmp
            try:
                for path, text in (("a/web.conf", "DOMAIN='a.com' APP_BACKEND_PORT='9100' TIME=''\n"
                                                  "DOMAIN='own.com' APP_BACKEND_PORT='9105' TIME=''\n"),
                                   ("b/deploy/b.com/port", "9101"), ("b/deploy/c.com/docker/port", "9102\n"),
                                   ("a/deploy/own.com/port", "9106")):
                    path = os.path.join(tmp, "data/users", path)
                    os.makedirs(os.path.dirname(path), exist_ok=True)
                    with open(path, "w") as fh:
                        fh.write(text)
                self.assertEqual(engine.ports_of_others(engine.Site("a", "own.com")), {"9100", "9101", "9102"})
            finally:
                engine.HESTIA = engine_home

    def test_fields(self):
        self.reject(branch="--upload-pack=id")
        self.reject(branch="a..b")
        self.reject(root_dir="../../etc")
        self.reject(output_dir="a/../../b")
        self.reject(build_cmd="npm run build\nid")
        self.reject(node_version="16")
        self.reject(app_type="shell")
        self.reject(port="70000")
        conf, _ = engine.clean_settings({"repo": "https://github.com/a/b", "root_dir": "/apps/web/"})
        self.assertEqual((conf["BRANCH"], conf["APP_TYPE"], conf["ROOT_DIR"]), ("main", "auto", "apps/web"))

    def test_conf_round_trip(self):
        with tempfile.TemporaryDirectory() as tmp:
            site = engine.Site("u", "example.com")
            site.state = tmp
            conf = dict.fromkeys(engine.FIELDS, "")
            conf["BUILD_CMD"] = "echo 'a' && REPO='x' \"$(id)\""
            site.save_conf(conf)
            self.assertEqual(site.conf, conf)


class Environment(unittest.TestCase):
    def test_dotenv(self):
        env = engine.parse_env('A=1\nexport B="x y" \n# C=2\nD=\'q#"\'\nE=v # note\nF="a\\"b"\nbad line\n')
        self.assertEqual(env, {"A": "1", "B": "x y", "D": 'q#"', "E": "v", "F": 'a"b'})

    def test_systemd_quoting(self):
        self.assertEqual(engine.sd_quote('a "b" $PORT 50% \\'), '"a \\"b\\" $$PORT 50%% \\\\"')
        # A value can never add a second variable.
        self.assertEqual(engine.env_file_text({"A": 'x"\nB=1'}), 'A="x\\" B=1"\n')

    def test_cloudflare_addresses(self):
        self.assertTrue(engine.is_cloudflare(["104.16.1.1", "2606:4700::1"]))
        self.assertFalse(engine.is_cloudflare(["104.16.1.1", "8.8.8.8"]))
        self.assertFalse(engine.is_cloudflare([]))


class Output(unittest.TestCase):
    def copy(self, data, limit):
        log = io.BytesIO()
        tail = engine.copy_output(io.BufferedReader(io.BytesIO(data)), log, limit)
        return log.getvalue(), tail

    def test_short_output_is_kept_as_is(self):
        self.assertEqual(self.copy(b"a\nPORT=9100\n", 100), (b"a\nPORT=9100\n", "a\nPORT=9100\n"))
        self.assertEqual(self.copy(b"0123456789", 4)[0], b"0123456789")

    def test_endless_output_is_cut_but_the_end_stays(self):
        log, tail = self.copy(b"x" * 5_000_000 + b"\nENOSPC\n", 1000)
        self.assertLess(len(log), 1000 + engine.LOG_TAIL + 10)
        self.assertTrue(log.endswith(b"ENOSPC\n") and tail.endswith("ENOSPC\n"))


class Webhook(unittest.TestCase):
    def test_both_content_types_of_github(self):
        body = json.dumps({"ref": "refs/heads/main"})
        for raw in (body.encode(), b"payload=" + urllib.parse.quote_plus(body).encode()):
            with tempfile.TemporaryDirectory() as tmp:
                site = mock.Mock(state=tmp, conf={"REPO": "r", "BRANCH": "main"})
                site.web = {"GIT_DEPLOY_SECRET": "s", "SUSPENDED": "no"}.get
                good = "sha256=" + hmac.new(b"s", raw, hashlib.sha256).hexdigest()
                with mock.patch.object(engine, "find_owner", return_value="a"), \
                        mock.patch.object(engine, "Site", return_value=site), \
                        mock.patch.object(engine, "cmd_schedule") as schedule:
                    for signature, calls in (("sha256=0", 0), (good, 1)):
                        with mock.patch.object(engine.sys, "stdin", mock.Mock(buffer=io.BytesIO(raw))):
                            engine.cmd_webhook("a.com", signature, "delivery-1")
                        self.assertEqual(schedule.call_count, calls)


class ShellLibraries(unittest.TestCase):
    def bash(self, script):
        with tempfile.TemporaryDirectory() as home:
            os.makedirs(f"{home}/data/queue")
            res = subprocess.run(["bash", "-c", script], text=True, capture_output=True,
                                 env={**os.environ, "HESTIA": home, "BIN": "/bin", "SRC": ROOT, "ROOT_USER": "admin"})
            self.assertEqual(res.stderr, "")
            return res.stdout.split()

    def test_zone_ownership(self):
        out = self.bash('''source "$SRC/func/cloudflare.sh"
            echo "ZONE='a.com' USER='ali' CREATED='yes'" > "$CF_ZONES_CONF"
            t() { cf_zone_allowed "$@" && echo yes || echo no; }
            t ali a.com; t veli a.com; t ali b.com; t admin b.com; t al a.com; CF_TRUSTED=yes t veli a.com''')
        self.assertEqual(out, ["yes", "no", "no", "yes", "no", "yes"])

    @unittest.skipUnless(shutil.which("flock") and os.path.isdir("/run/lock"), "needs flock")
    def test_ssl_queue(self):
        out = self.bash('''source "$SRC/func/auto-ssl.sh"
            auto_ssl_set ali a.com 1 0 0; auto_ssl_set ali xa.com 1 0 0; auto_ssl_set ali a.com 1 2 9
            auto_ssl_set ali xa.com; cat "$AUTO_SSL_QUEUE"''')
        self.assertEqual(out, ["ali|a.com|1|2|9"])


if __name__ == "__main__":
    unittest.main()
