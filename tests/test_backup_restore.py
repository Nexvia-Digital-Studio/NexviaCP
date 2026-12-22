"""Backup helpers, Exim sender rules and web templates."""
import glob
import os
import shutil
import subprocess
import sys
import tempfile
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
BASH = next((b for b in ("/opt/homebrew/bin/bash", "/bin/bash") if os.path.exists(b)), "bash")


class RestoreKeys(unittest.TestCase):
    def test_unknown_keys_survive(self):
        old = ("DOMAIN='a.com' IP='1.1.1.1' TPL='old' SUSPENDED='yes' U_DISK='5' WAF='block' "
               "GIT_DEPLOY_SECRET='abc' APP_TYPE='node' TIME='1' DATE='2'")
        new = "DOMAIN='a.com' IP='2.2.2.2' TPL='default' SUSPENDED='no' TIME='3' DATE='4'"
        out = subprocess.run([BASH, "-c", f". {ROOT}/func/backup-deploy.sh; restore_web_keys \"$1\" \"$2\"", "_",
                              old, new], capture_output=True, text=True, check=True).stdout.strip()
        self.assertEqual(out, "DOMAIN='a.com' IP='2.2.2.2' TPL='default' SUSPENDED='no' WAF='block' "
                              "GIT_DEPLOY_SECRET='abc' APP_TYPE='node' TIME='3' DATE='4'")


class Exim(unittest.TestCase):
    def test_templates_have_sender_check(self):
        script = os.path.join(ROOT, "lib/nexvia-exim-sender-check.py")
        for path in glob.glob(os.path.join(ROOT, "install/deb/exim/exim4.conf*.template")):
            with tempfile.TemporaryDirectory() as tmp:
                copy = shutil.copy(path, tmp)
                self.assertEqual(subprocess.run([sys.executable, script, copy]).returncode, 3, path)

    def test_unknown_config_is_left_alone(self):
        with tempfile.NamedTemporaryFile("w+") as fh:
            fh.write("something else\n")
            fh.flush()
            res = subprocess.run([sys.executable, os.path.join(ROOT, "lib/nexvia-exim-sender-check.py"), fh.name],
                                 capture_output=True)
            self.assertEqual(res.returncode, 1)
            fh.seek(0)
            self.assertEqual(fh.read(), "something else\n")


class ProxyTemplates(unittest.TestCase):
    def test_listen_on_the_proxy_port(self):
        """nginx in front of Apache: listening on Apache's port blocks every nginx reload."""
        for path in glob.glob(os.path.join(ROOT, "install/deb/templates/web/nginx/*.*tpl")):
            with open(path) as fh:
                for line in fh:
                    if line.strip().startswith("listen"):
                        self.assertNotIn("web_port%", line, path)
                        self.assertNotIn("web_ssl_port%", line, path)


if __name__ == "__main__":
    unittest.main()
