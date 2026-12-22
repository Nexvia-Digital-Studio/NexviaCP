from contextlib import redirect_stdout
from datetime import datetime
from io import StringIO
import runpy
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch


worker = runpy.run_path(str(Path(__file__).resolve().parents[1] / "install/deb/nexvia-mail-abuse"))
read_activity = worker["read_activity"]
decision = worker["decision"]


class TestMailAbuse(unittest.TestCase):
    def test_abuse_is_attributed_to_login_instead_of_envelope_sender(self):
        timestamp = "2026-12-15 14:00:00"
        lines = []
        for index in range(26):
            msg = f"Ab{index}-Cd-Ef"
            lines.append(
                f"{timestamp} {msg} <= innocent@example.org H=mail [192.0.2.1] "
                "P=esmtpsa X=TLS CV=no SNI=panel.example.org "
                "A=dovecot_login:customer@example.org S=1234"
            )
            status = "**" if index < 7 else "=>"
            rejection = (
                ": SMTP error from remote mail server after end of data: "
                "550-5.7.1 likely unsolicited mail"
                if index < 7 else ""
            )
            lines.append(
                f"{timestamp} {msg} {status} person{index}@example.net "
                f"R=dnslookup T=remote_smtp H=mx.example.net [192.0.2.2]{rejection}"
            )
        lines.append(
            f"{timestamp} forged-Cd-Ef <= innocent@example.org P=esmtps S=1234 "
            'T=" P=esmtpsa A=dovecot_login:innocent@example.org S=5678"'
        )
        lines.append(
            f"{timestamp} forged-Cd-Ef ** to@example.net R=dnslookup T=remote_smtp "
            "H=mx.example.net [192.0.2.2]: SMTP error from remote mail server after RCPT: "
            "550-5.7.1 likely unsolicited mail"
        )
        targets, rejects = read_activity(reversed(lines))
        self.assertEqual(set(targets), {"customer@example.org"})
        self.assertEqual(decision(targets["customer@example.org"], rejects["customer@example.org"]), ("hold", 26, 7))

    def test_volume_and_a_single_bulk_message_cannot_start_a_hold(self):
        targets = {f"person{index}@example.net" for index in range(30)}
        self.assertEqual(decision(targets, set()), ("alert", 30, 0))
        self.assertEqual(decision(targets, {("one", target) for target in targets}), ("alert", 30, 30))

    def test_invalid_mailboxes_and_temporary_errors_are_not_spam_rejections(self):
        timestamp = "2026-12-15 14:00:00"
        prefix = f"{timestamp} Ab-Cd-Ef "
        lines = [
            prefix + "<= ops@example.org P=esmtpa A=dovecot_plain:ops@example.org S=1234",
            prefix + "** missing@example.net R=dnslookup T=remote_smtp: "
            "SMTP error from remote mail server after RCPT: 550 5.1.1 mailbox unavailable",
            prefix + "== trylater@example.net R=dnslookup T=remote_smtp: "
            "SMTP error from remote mail server after end of data: 451 4.7.1 suspected spam",
        ]
        targets, rejects = read_activity(lines)
        self.assertEqual(decision(targets["ops@example.org"], rejects["ops@example.org"]), ("", 2, 0))

    def test_worker_publishes_only_the_offending_account_and_deduplicates_alerts(self):
        abuse, legitimate = "abuse@example.org", "legitimate@example.org"
        audience = {f"person{index}@example.net" for index in range(30)}
        failures = {(f"id{index}", f"person{index}@example.net") for index in range(8)}
        timestamp = datetime.now().isoformat(sep=" ", timespec="seconds")
        emitted = []

        def notify(event):
            emitted.append(event)
            return True

        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            log = root / "mainlog"
            log.write_text(f"{timestamp} fixture\n")
            holds = root / "holds"
            main = worker["main"]
            with patch.dict(main.__globals__, {
                "STATE": root / "state.json",
                "HOLDS": holds,
                "LOGS": (log,),
                "read_activity": lambda lines: (
                    {abuse: audience, legitimate: audience}, {abuse: failures, legitimate: set()}
                ),
                "notify": notify,
            }), patch.object(sys, "argv", ["nexvia-mail-abuse"]), redirect_stdout(StringIO()):
                main()
                main()
            self.assertRegex(holds.read_text(), rf"^{abuse}: \d+\n$")
            self.assertEqual(emitted, [[abuse, "hold", 30, 8], [legitimate, "alert", 30, 0]])


if __name__ == "__main__":
    unittest.main()
