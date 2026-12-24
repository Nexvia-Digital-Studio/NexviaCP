"""An update never puts an old compiled UI on the panel."""

from __future__ import annotations

import os
import subprocess
import tempfile
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent
SOURCES = ("web/js/src/index.js", "web/css/src/nexvia-modern.css", "build.js", "package-lock.json")
OUTPUTS = (
    "web/js/dist/main.min.js", "web/css/nexvia-modern.min.css",
    "web/css/themes/default.min.css", "web/css/themes/dark.min.css",
)


class TestUiAssets(unittest.TestCase):
    def setUp(self) -> None:
        tmp = tempfile.TemporaryDirectory(prefix="nx-ui-test-")
        self.addCleanup(tmp.cleanup)
        self.dir = Path(tmp.name)
        for name in SOURCES:
            self.put(name, 1000)
        for name in OUTPUTS:
            self.put(name, 2000)

    def put(self, name: str, mtime: int) -> None:
        path = self.dir / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text("x")
        os.utime(path, (mtime, mtime))

    def call(self, function: str, npm: str = "exit 1") -> int:
        tools = self.dir / "path"
        tools.mkdir(exist_ok=True)
        (tools / "npm").write_text(f"#!/bin/bash\n{npm}\n")
        (tools / "npm").chmod(0o755)
        return subprocess.run(
            ["bash", "-c", f'source func/ui-assets.sh; {function} "$1"', "bash", str(self.dir)],
            cwd=REPO_ROOT, env={**os.environ, "PATH": f"{tools}:{os.environ['PATH']}"},
            capture_output=True, check=False,
        ).returncode

    def test_current_build_is_accepted(self) -> None:
        self.assertEqual(self.call("ui_assets_current"), 0)

    def test_fresh_js_does_not_hide_an_old_stylesheet(self) -> None:
        # 2026-12-23: git pull renewed main.min.js together with the CSS source
        self.put("web/css/src/nexvia-modern.css", 3000)
        self.put("web/js/dist/main.min.js", 3000)
        self.assertNotEqual(self.call("ui_assets_current"), 0)

    def test_missing_output_is_not_current(self) -> None:
        for name in OUTPUTS:
            with self.subTest(name):
                (self.dir / name).unlink()
                self.assertNotEqual(self.call("ui_assets_current"), 0)
                self.put(name, 2000)

    def test_build_must_renew_every_output(self) -> None:
        self.put("web/css/src/nexvia-modern.css", 3000)
        self.assertNotEqual(self.call("build_ui_assets"), 0)
        self.assertNotEqual(self.call("build_ui_assets", "touch web/js/dist/main.min.js"), 0)
        self.assertEqual(self.call("build_ui_assets", "touch " + " ".join(OUTPUTS)), 0)

    def test_compiled_files_are_not_tracked(self) -> None:
        tracked = subprocess.run(
            ["git", "ls-files", "web/js/dist", "web/css/*.min.css"], cwd=REPO_ROOT, capture_output=True, text=True, check=True,
        ).stdout
        self.assertEqual(tracked, "")


if __name__ == "__main__":
    unittest.main()
