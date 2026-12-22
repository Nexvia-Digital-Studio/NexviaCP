import hashlib
import importlib.util
import os
import pathlib
import tempfile
import unittest
from unittest import mock

ROOT = pathlib.Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("aide_report", ROOT / "lib/nexvia-aide-report.py")
report = importlib.util.module_from_spec(spec)
spec.loader.exec_module(report)

SAMPLE = """AIDE found differences between database and filesystem!!

Added entries:
---------------------------------------------------

f++++++++++++++++: /etc/cron.d/evil
f++++++++++++++++: /etc/with%20space

Removed entries:
---------------------------------------------------

f----------------: /usr/bin/gone

Changed entries:
---------------------------------------------------

f   ...    .H..  : /etc/ssh/sshd_config
d = ... mc.. .. .: /etc

---------------------------------------------------
Detailed information about changes:
---------------------------------------------------

File: /etc/ssh/sshd_config
 SHA256   : aaa: /not/a/path
"""


class ParseTest(unittest.TestCase):
    def test_kinds_and_paths(self):
        self.assertEqual(report.parse(SAMPLE), [
            ("added", "/etc/cron.d/evil"), ("added", "/etc/with space"), ("removed", "/usr/bin/gone"),
            ("changed", "/etc/ssh/sshd_config"), ("changed", "/etc")])


class ExplainTest(unittest.TestCase):
    def setUp(self):
        self.tmp = pathlib.Path(tempfile.mkdtemp())
        self.hestia, self.source = self.tmp / "hestia", self.tmp / "src"
        for base in (self.hestia, self.source):
            (base / "bin").mkdir(parents=True)
        pattern = report.re.compile(rf"^{self.hestia}/((?:bin|func|lib|web|install)/.*)$")
        for patch in (mock.patch.object(report, "PANEL", pattern),
                      mock.patch.object(report, "source_dir", lambda: str(self.source)),
                      mock.patch.object(report, "packages_changed_since", lambda since: self.apt)):
            patch.start()
            self.addCleanup(patch.stop)
        self.apt = False

    def put(self, path, text="x"):
        path.write_text(text)
        return str(path)

    def test_panel_file_must_equal_the_source(self):
        live = self.put(self.hestia / "bin/v-a", "same")
        self.assertFalse(report.explained("added", live, 0))
        self.put(self.source / "bin/v-a", "same")
        self.assertTrue(report.explained("changed", live, 0))
        self.put(self.source / "bin/v-a", "other")
        self.assertFalse(report.explained("changed", live, 0))

    def test_panel_removal(self):
        gone = str(self.hestia / "bin/v-old")
        self.assertTrue(report.explained("removed", gone, 0))
        self.put(self.source / "bin/v-old")
        self.assertFalse(report.explained("removed", gone, 0))

    def test_package_file_must_have_the_packaged_content(self):
        tool = self.put(self.tmp / "tool", "good")
        sums = {tool: {hashlib.md5(b"good").hexdigest()}}
        with mock.patch.object(report, "package_sums", lambda: sums):
            self.assertTrue(report.explained("changed", tool, 0))
            self.put(self.tmp / "tool", "trojan")
            self.apt = True
            self.assertFalse(report.explained("changed", tool, 0))

    def test_ucf_file_must_be_registered_and_as_shipped(self):
        ini = self.put(self.tmp / "a.ini", "good")
        sums = {"/usr/share/x/a.ini": {hashlib.md5(b"good").hexdigest()}}
        report.shipped_sums.cache_clear()
        self.addCleanup(report.shipped_sums.cache_clear)
        with mock.patch.object(report, "package_sums", lambda: sums):
            with mock.patch.object(report, "ucf_paths", lambda: {ini}):
                self.assertTrue(report.explained("added", ini, 0))
                self.put(self.tmp / "a.ini", "edited")
                self.assertFalse(report.explained("added", ini, 0))
            self.put(self.tmp / "a.ini", "good")
            self.assertFalse(report.explained("added", ini, 0))

    def test_new_setuid_bit_is_reported(self):
        tool = self.put(self.tmp / "tool", "good")
        os.chmod(tool, 0o4755)
        with mock.patch.object(report, "package_sums", lambda: {tool: {hashlib.md5(b"good").hexdigest()}}):
            self.assertFalse(report.explained("changed", tool, 0))

    def test_removal_needs_package_activity(self):
        self.assertFalse(report.explained("removed", "/usr/bin/nexvia-none", 0))
        self.apt = True
        self.assertTrue(report.explained("removed", "/usr/bin/nexvia-none", 0))
        self.assertFalse(report.explained("removed", "/etc/nexvia-own.conf", 0))


if __name__ == "__main__":
    unittest.main()
