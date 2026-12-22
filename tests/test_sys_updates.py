"""Panel update status, Dovecot settings sync and limits of blue-green containers."""

from __future__ import annotations

import json
import os
import subprocess
import tempfile
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent


class ShellTest(unittest.TestCase):
    def setUp(self) -> None:
        tmp = tempfile.TemporaryDirectory(prefix="nx-updates-test-")
        self.addCleanup(tmp.cleanup)
        self.dir = Path(tmp.name)
        (self.dir / "path").mkdir()

    def command(self, name: str, body: str) -> None:
        path = self.dir / "path" / name
        path.write_text("#!/bin/bash\n" + body, encoding="utf-8")
        path.chmod(0o755)

    def bash(self, script: str, *args: str, **env: str) -> subprocess.CompletedProcess:
        return subprocess.run(
            ["bash", "-c", script, "bash", *args], capture_output=True, text=True, cwd=REPO_ROOT, check=False,
            env={**os.environ, "PATH": f"{self.dir / 'path'}:{os.environ['PATH']}", **env},
        )


class TestDovecotSync(ShellTest):
    def setUp(self) -> None:
        super().setUp()
        self.src, self.dst = self.dir / "src", self.dir / "dst"
        self.src.mkdir()
        self.dst.mkdir()
        (self.dst / "10-auth.conf").write_text("old\n")
        # Stand-in for Dovecot's own check: a file containing "broken" is an error
        self.command("doveconf", f'! grep -rq broken "{self.dst}" || {{ echo "Fatal: broken" >&2; exit 89; }}\n')
        self.command("systemctl", f'echo "$*" >> "{self.dir}/reloads"\n')

    def sync(self) -> subprocess.CompletedProcess:
        return self.bash('source func/dovecot.sh; sync_dovecot_conf "$1" "$2"', str(self.src), str(self.dst))

    def test_valid_settings_are_applied_once(self) -> None:
        (self.src / "10-auth.conf").write_text("new\n")
        self.assertEqual(self.sync().returncode, 0)
        self.assertEqual(self.sync().returncode, 0)
        self.assertEqual((self.dst / "10-auth.conf").read_text(), "new\n")
        self.assertEqual((self.dir / "reloads").read_text(), "reload dovecot\n")

    def test_rejected_settings_are_taken_back(self) -> None:
        (self.src / "10-auth.conf").write_text("broken\n")
        (self.src / "99-new.conf").write_text("x\n")
        self.assertEqual(self.sync().returncode, 1)
        self.assertEqual({p.name: p.read_text() for p in self.dst.iterdir()}, {"10-auth.conf": "old\n"})
        self.assertFalse((self.dir / "reloads").exists())


class TestUpdateStatus(ShellTest):
    def status(self, answer: str, installed: str | None) -> str:
        (self.dir / "conf").mkdir(exist_ok=True)
        if installed:
            (self.dir / "conf" / "nexvia-commit").write_text(installed + "\n")
        self.command("curl", 'cat > /dev/null < /dev/null; printf "%s" "$ANSWER"\n')
        res = self.bash("bash bin/v-check-sys-nexvia-updates json", HESTIA=str(self.dir), ANSWER=answer)
        return json.loads(res.stdout)["nexvia"]["up_to_date"]

    def test_installed_commit_is_compared(self) -> None:
        answer = json.dumps({"sha": "a" * 40, "commit": {"message": "m"}})
        self.assertEqual(self.status(answer, None), "unknown")
        self.assertEqual(self.status(answer, "a" * 40), "yes")
        self.assertEqual(self.status(answer, "b" * 40), "no")
        self.assertEqual(self.status('{"message": "rate limited"}', "b" * 40), "unknown")


class TestGreenContainerLimits(ShellTest):
    def test_limits_reach_docker_run(self) -> None:
        app = self.dir / "apps" / "shop"
        (app / "repo").mkdir(parents=True)
        config = {"services": {"web": {
            "image": "x", "ports": [{"target": 80}], "mem_limit": "134217728", "read_only": True,
            "extra_hosts": ["host.docker.internal=host-gateway"], "cap_drop": ["ALL"],
            "ulimits": {"nofile": {"soft": 1, "hard": 2}},
            "deploy": {"resources": {"limits": {"cpus": 0.5, "pids": 50}}},
        }}}
        (self.dir / "config.json").write_text(json.dumps(config))
        self.command("docker", f'[ "$1" = compose ] && exec cat "{self.dir}/config.json"\n'
                               f'printf "%s\\n" "$@" > "{self.dir}/run"\n')
        res = self.bash(
            'eval "$(sed -n "/^docker_app_green_run()/,/^}/p" func/docker-app.sh)"; docker_app_green_run shop web 9100 g1',
            DOCKER_APPS_DIR=str(self.dir / "apps"),
        )
        self.assertEqual(res.returncode, 0, res.stderr)
        args = (self.dir / "run").read_text().split("\n")
        for flag, value in (
            ("--memory", "134217728"), ("--cpus", "0.5"), ("--pids-limit", "50"), ("--cap-drop", "ALL"),
            ("--add-host", "host.docker.internal:host-gateway"), ("--ulimit", "nofile=1:2"),
        ):
            self.assertEqual(args[args.index(flag) + 1], value)
        self.assertIn("--read-only", args)


if __name__ == "__main__":
    unittest.main()
