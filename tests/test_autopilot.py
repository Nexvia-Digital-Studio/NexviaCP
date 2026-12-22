"""Comprehensive test suite for NexviaCP Unified Smart Autopilot Engine & upgraded autonomous modules."""

from __future__ import annotations

import importlib.util
import json
import os
import subprocess
import sys
import tempfile
import time
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path
from unittest import mock

REPO_ROOT = Path(__file__).resolve().parent.parent
LIB_DIR = REPO_ROOT / "lib"
if str(LIB_DIR) not in sys.path:
    sys.path.insert(0, str(LIB_DIR))

from nexvia_autopilot import correlator
from nexvia_autopilot.analytics import build_analytics
from nexvia_autopilot.correlator import _memory_mb, correlate_and_react
from nexvia_autopilot.executor import (
    approve_queued_action,
    dispatch_action,
    rollback_recorded_action,
)
from nexvia_autopilot.policy import get_module_mode, load_policy, save_policy, set_global_enabled, set_module_mode
from nexvia_autopilot.store import (
    check_circuit_breaker,
    clear_attack_lock,
    is_under_attack,
    list_approvals,
    record_breaker_event,
    reset_circuit_breaker,
    set_attack_lock,
)
from nexvia_autopilot.telemetry import (
    parse_nginx_line,
    parse_nginx_timestamp,
    parse_psi_text,
    tail_file_incremental,
)


def _load_script_module(name: str, path: Path):
    spec = importlib.util.spec_from_file_location(name, str(path))
    assert spec is not None and spec.loader is not None
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


class TestAutopilotCore(unittest.TestCase):
    def setUp(self) -> None:
        self._tmp = tempfile.TemporaryDirectory(prefix="nx-autopilot-test-")
        self.state_dir = Path(self._tmp.name) / "autopilot"
        self.state_dir.mkdir(parents=True, exist_ok=True)
        self._old_env = os.environ.get("NEXVIA_AUTOPILOT_DIR")
        os.environ["NEXVIA_AUTOPILOT_DIR"] = str(self.state_dir)

    def tearDown(self) -> None:
        if self._old_env is None:
            os.environ.pop("NEXVIA_AUTOPILOT_DIR", None)
        else:
            os.environ["NEXVIA_AUTOPILOT_DIR"] = self._old_env
        self._tmp.cleanup()

    def test_hybrid_policy_defaults_and_clamping(self) -> None:
        pol = load_policy()
        self.assertTrue(pol["enabled"])
        self.assertEqual(get_module_mode("healing", pol), "auto")
        self.assertEqual(get_module_mode("resources", pol), "auto")
        self.assertEqual(get_module_mode("ddos", pol), "auto")
        self.assertEqual(get_module_mode("waf", pol), "approve")
        self.assertEqual(get_module_mode("malware", pol), "approve")
        self.assertEqual(get_module_mode("db_optimizer", pol), "approve")

        set_module_mode("waf", "auto")
        self.assertEqual(get_module_mode("waf"), "auto")

        set_global_enabled(False)
        self.assertEqual(get_module_mode("healing"), "off")
        set_global_enabled(True)

        pol = load_policy()
        pol["safety"]["host_ram_budget_pct"] = 999
        saved = save_policy(pol)
        self.assertEqual(saved["safety"]["host_ram_budget_pct"], 95)

    def test_telemetry_tz_quoted_status_psi_and_offsets(self) -> None:
        # UTC+3 timestamp must parse cleanly to exact UTC epoch
        ts_plus3 = parse_nginx_timestamp("09/Dec/2026:16:00:00 +0300")
        ts_utc = parse_nginx_timestamp("09/Dec/2026:13:00:00 +0000")
        self.assertIsNotNone(ts_plus3)
        self.assertEqual(ts_plus3, ts_utc)

        # Quoted status (Hestia format) & unquoted status (Combined format)
        ev_quoted = parse_nginx_line(
            '203.0.113.42 - - [09/Dec/2026:16:00:00 +0300] "GET /wp-login.php HTTP/2.0" "403" "512" "-" "sqlmap/1.7"'
        )
        self.assertIsNotNone(ev_quoted)
        assert ev_quoted is not None
        self.assertEqual(ev_quoted.status, 403)
        self.assertEqual(ev_quoted.body_bytes, 512)
        self.assertTrue(ev_quoted.is_bot)

        ev_plain = parse_nginx_line(
            '198.51.100.5 - - [09/Dec/2026:16:00:01 +0300] "GET /assets/app.js HTTP/2.0" 200 1024 "-" "Mozilla/5.0"'
        )
        self.assertIsNotNone(ev_plain)
        assert ev_plain is not None
        self.assertEqual(ev_plain.status, 200)
        self.assertTrue(ev_plain.is_static)

        # Linux space-separated PSI format
        psi_sample = "some avg10=4.20 avg60=17.85 avg300=9.10 total=123456\nfull avg10=1.00 avg60=3.50 avg300=1.20 total=789\n"
        self.assertAlmostEqual(parse_psi_text(psi_sample, metric="avg60", level="some"), 17.85)
        self.assertAlmostEqual(parse_psi_text(psi_sample, metric="avg60", level="full"), 3.50)

        # Incremental offset reader + rotation handling
        log_f = Path(self._tmp.name) / "site.log"
        log_f.write_text("line1\nline2\n", encoding="utf-8")
        first = tail_file_incremental(log_f, "test_consumer")
        self.assertEqual(first, ["line1", "line2"])
        second = tail_file_incremental(log_f, "test_consumer")
        self.assertEqual(second, [])
        with log_f.open("a", encoding="utf-8") as fh:
            fh.write("line3\n")
        third = tail_file_incremental(log_f, "test_consumer")
        self.assertEqual(third, ["line3"])

    def test_approval_queue_rollback_and_circuit_breaker(self) -> None:
        # WAF defaults to approve -> queues deduplicated approval
        r1 = dispatch_action(
            module="waf",
            action_type="firewall_ban",
            target="198.51.100.77",
            title="Ban Repeat Offender",
            summary="Ban 198.51.100.77 on WEB chain",
            payload={"ip": "198.51.100.77", "chain": "WEB"},
            rollback_spec={"action_type": "firewall_unban", "payload": {"ip": "198.51.100.77", "chain": "WEB"}},
            severity="high",
        )
        self.assertEqual(r1["disposition"], "queued_for_approval")
        apr_id = r1["approval"]["id"]

        # Duplicate proposal increments occurrences instead of creating duplicate row
        r2 = dispatch_action(
            module="waf",
            action_type="firewall_ban",
            target="198.51.100.77",
            title="Ban Repeat Offender",
            summary="Ban 198.51.100.77 on WEB chain",
            payload={"ip": "198.51.100.77", "chain": "WEB"},
        )
        self.assertEqual(r2["approval"]["id"], apr_id)
        self.assertEqual(len(list_approvals(status="pending")), 1)

        # Approve (dry-run) -> creates rollbackable action journal entry
        app_res = approve_queued_action(apr_id, actor="admin", dry_run=True)
        self.assertEqual(app_res["rc"], 0)
        act_id = app_res["action"]["id"]
        self.assertTrue(app_res["action"]["rollback_available"])

        # Rollback (dry-run) executes cleanly
        rb_res = rollback_recorded_action(act_id, actor="admin", dry_run=True)
        self.assertEqual(rb_res["rc"], 0)
        self.assertIn("v-delete-firewall-ban", rb_res["output"])

        # Circuit breaker trips after 3 restarts in window
        for _ in range(3):
            record_breaker_event("heal:test-app", max_count=3, window_sec=1800)
        brk = check_circuit_breaker("heal:test-app", max_count=3, window_sec=1800)
        self.assertTrue(brk["open"])

        blocked = dispatch_action(
            module="healing",
            action_type="service_restart",
            target="test-app",
            title="Restart test-app",
            summary="Restart failed test-app",
            payload={"service": "test-app"},
            breaker_key="heal:test-app",
            dry_run=True,
        )
        self.assertEqual(blocked["disposition"], "blocked_by_circuit_breaker")

        reset_circuit_breaker("heal:test-app")
        self.assertFalse(check_circuit_breaker("heal:test-app", max_count=3, window_sec=1800)["open"])

    def test_cross_module_waf_offender_correlation_respects_whitelist(self) -> None:
        log_dir = Path(self._tmp.name) / "domains"
        log_dir.mkdir(parents=True, exist_ok=True)
        tz_plus3 = timezone(timedelta(hours=3))
        now_str = datetime.now(tz_plus3).strftime("%d/%b/%Y:%H:%M:%S %z")

        lines = []
        # External attacker triggers 20 HTTP 403 blocks
        for _ in range(20):
            lines.append(f'203.0.113.99 - - [{now_str}] "GET /admin.php HTTP/2.0" "403" "128" "-" "nikto"')
        # Localhost/private IP triggers 25 HTTP 403 blocks -> MUST NEVER be banned!
        for _ in range(25):
            lines.append(f'127.0.0.1 - - [{now_str}] "GET /test HTTP/2.0" "403" "128" "-" "curl/8.0"')
        (log_dir / "shop.example.com.log").write_text("\n".join(lines) + "\n", encoding="utf-8")

        res = correlate_and_react(nginx_log_dir=log_dir, dry_run=True)
        pending = list_approvals(status="pending")
        targets = [p["target"] for p in pending]
        self.assertIn("203.0.113.99", targets)
        self.assertNotIn("127.0.0.1", targets)
        self.assertGreaterEqual(res["incidents_updated"], 1)

    def test_proxy_edges_and_own_addresses_are_never_banned(self) -> None:
        root = Path(self._tmp.name)
        (root / "data" / "ips").mkdir(parents=True, exist_ok=True)
        (root / "data" / "ips" / "198.51.100.7").write_text("OWNER='admin'\n", encoding="utf-8")
        proxy = root / "cloudflare.inc"
        proxy.write_text("set_real_ip_from 173.245.48.0/20;\n#set_real_ip_from 203.0.113.0/24;\nreal_ip_header CF-Connecting-IP;\n", encoding="utf-8")
        with mock.patch.object(correlator, "TRUSTED_PROXY_CONF", proxy), mock.patch.object(correlator, "get_hestia_dir", return_value=root):
            wl = correlator._load_whitelist_ips()
        self.assertTrue(correlator._is_whitelisted("173.245.50.1", wl))
        self.assertTrue(correlator._is_whitelisted("198.51.100.7", wl))
        self.assertFalse(correlator._is_whitelisted("203.0.113.9", wl))

    def test_waf_offender_found_in_panel_log_format(self) -> None:
        # install/deb/nginx/nginx.conf: the request is not quoted, the status is
        log_dir = Path(self._tmp.name) / "native"
        log_dir.mkdir()
        now_str = datetime.now(timezone.utc).strftime("%d/%b/%Y:%H:%M:%S %z")
        line = f'203.0.113.77 - - [{now_str}] GET /wp-login.php HTTP/2.0 "403" 128 "-" "nikto" "-" 0.001\n'
        (log_dir / "shop.example.com.log").write_text(line * 20, encoding="utf-8")

        correlate_and_react(nginx_log_dir=log_dir, dry_run=True)
        self.assertIn("203.0.113.77", [p["target"] for p in list_approvals(status="pending")])

    def test_governance_memory_sizes(self) -> None:
        self.assertEqual([_memory_mb(v) for v in ("512M", "2G", "unlimited", None)], [512, 2048, 0, 0])

    def test_ddos_guard_trusts_forwarded_for_only_from_own_proxy(self) -> None:
        ddos = _load_script_module("nexvia_ddos_guard_xff", LIB_DIR / "nexvia-ddos-guard.py")
        self.assertEqual(ddos._client_of("8.8.8.8", "1.1.1.1"), "8.8.8.8")
        self.assertEqual(ddos._client_of("127.0.0.1", "1.1.1.1, 10.0.0.2"), "1.1.1.1")
        self.assertEqual(ddos._client_of("8.8.8.8", "-"), "8.8.8.8")

    def test_ddos_guard_tz_psi_and_targeted_zone(self) -> None:
        ddos = _load_script_module("nexvia_ddos_guard", LIB_DIR / "nexvia-ddos-guard.py")
        # PSI parser fix
        self.assertAlmostEqual(
            ddos._parse_psi_line("some avg10=2.00 avg60=14.50 avg300=5.00 total=100\n"),
            14.50,
        )
        # TZ-aware UTC parsing
        dt = ddos._parse_nginx_ts_utc("09/Dec/2026:16:30:00 +0300")
        self.assertIsNotNone(dt)
        self.assertEqual(dt.tzinfo, timezone.utc)
        self.assertEqual(dt.hour, 13)

        # Targeted zone selection: only a.test should be escalated
        fake = ddos.FakeCF()
        orig_z, orig_g, orig_s = ddos.cf_zones, ddos.cf_get_level, ddos.cf_set_level
        try:
            ddos.cf_zones, ddos.cf_get_level, ddos.cf_set_level = fake.zones, fake.get, fake.set
            st = {}
            changed, kept, failed = ddos.engage(st, target_domains=["api.a.test"])
            self.assertEqual(changed, ["a.test"])
            self.assertEqual(fake.levels["z1"], "under_attack")
            self.assertEqual(fake.levels["z2"], "high")  # untouched!
        finally:
            ddos.cf_zones, ddos.cf_get_level, ddos.cf_set_level = orig_z, orig_g, orig_s

    def test_ddos_guard_scanner_burst_does_not_escalate(self) -> None:
        ddos = _load_script_module("nexvia_ddos_guard_scan", LIB_DIR / "nexvia-ddos-guard.py")
        idle_base = {"req": 0.0, "rt_med": 0.05, "syn_recv": 0.0, "load1": None, "samples": 200}
        calm_sys = {"psi_cpu": 0.2, "psi_mem": 0.0, "syn_recv": 2, "load1": 0.4, "cores": 8}

        for req, err4 in ((383, 365), (763, 760)):
            m = {
                "req": req,
                "uniq": 4,
                "top_share": 0.99,
                "rt_med": 0.005,
                "err_rate": err4 / req,
                "err4": err4,
                "err5": 0,
                "bot_ua": 0,
            }
            sc, _ = ddos.compute_score(m, calm_sys, idle_base)
            self.assertLess(sc, ddos.ATTACK_ON)

        flood_m = {
            "req": 1200,
            "uniq": 3,
            "top_share": 0.95,
            "rt_med": 0.05,
            "err_rate": 0.0,
            "err4": 0,
            "err5": 0,
            "bot_ua": 0,
        }
        sc_flood, _ = ddos.compute_score(flood_m, calm_sys, idle_base)
        self.assertGreaterEqual(sc_flood, ddos.ATTACK_ON)

    def test_demand_engine_utc_plus3_and_attack_lock(self) -> None:
        de = _load_script_module("nexvia_demand_engine", LIB_DIR / "nexvia-demand-engine.py")
        # UTC+3 timestamp must match real UTC epoch (previously dropped 100% of requests on UTC+3!)
        now_utc = int(time.time())
        tz_plus3 = timezone(timedelta(hours=3))
        ts_local = datetime.fromtimestamp(now_utc - 60, tz=tz_plus3).strftime("%d/%b/%Y:%H:%M:%S %z")
        parsed = de.parse_ts(ts_local)
        self.assertIsNotNone(parsed)
        self.assertLess(abs(parsed - (now_utc - 60)), 3)

        # Write slow traffic log in UTC+3 and set attack lock -> must NOT scale to busy/boosted
        gov_dir = Path(self._tmp.name) / "gov"
        gov_dir.mkdir(parents=True, exist_ok=True)
        log_p = Path(self._tmp.name) / "victim.log"
        rows = []
        for i in range(80):
            ts_i = datetime.fromtimestamp(now_utc - (i % 200) - 5, tz=tz_plus3).strftime("%d/%b/%Y:%H:%M:%S %z")
            rows.append(f'203.0.113.{i % 10 + 1} - - [{ts_i}] "GET /api/heavy HTTP/2.0" 200 500 "-" "Mozilla/5.0" "" 3.500')
        log_p.write_text("\n".join(rows) + "\n", encoding="utf-8")

        set_attack_lock("victim.test", score=88.0, reason="DDoS test", ttl_sec=600)
        self.assertTrue(is_under_attack("victim.test"))

        res, _ = de.run(de.Args(user="u1", domain="victim.test", gov_dir=str(gov_dir), dry_run=True, log=str(log_p)))
        self.assertGreater(res["REQ_COUNT_10M"], 50)  # proves UTC+3 lines were NOT dropped!
        self.assertEqual(res["STATUS"], "active")     # proves attack lock capped scale-up!
        self.assertIn("attack_lock_capped", res["REASONS"])
        self.assertTrue(res["ATTACK_LOCKED"])
        clear_attack_lock("victim.test")

    def test_analytics_global_and_domain_filtered(self) -> None:
        gov_dir = Path(self._tmp.name) / "gov"
        log_dir = Path(self._tmp.name) / "logs"
        anom_dir = Path(self._tmp.name) / "anom"
        gov_dir.mkdir(parents=True, exist_ok=True)
        log_dir.mkdir(parents=True, exist_ok=True)
        anom_dir.mkdir(parents=True, exist_ok=True)

        tz_plus3 = timezone(timedelta(hours=3))
        now_str = datetime.now(tz_plus3).strftime("%d/%b/%Y:%H:%M:%S %z")
        (log_dir / "site-a.test.log").write_text(
            f'198.51.100.10 - - [{now_str}] "GET /wp-login.php HTTP/2.0" "403" "128" "-" "sqlmap/1.7"\n'
            f'198.51.100.11 - - [{now_str}] "GET /pricing HTTP/2.0" "200" "4096" "-" "Mozilla/5.0"\n',
            encoding="utf-8",
        )
        (log_dir / "site-b.test.log").write_text(
            f'198.51.100.22 - - [{now_str}] "GET /api/health HTTP/2.0" "502" "64" "-" "Mozilla/5.0"\n',
            encoding="utf-8",
        )
        (gov_dir / "ddos-history.jsonl").write_text(
            json.dumps({"ts": int(time.time()) - 60, "req": 120, "score": 68.5, "err_rate": 0.4, "load1": 1.5, "syn_recv": 2}) + "\n",
            encoding="utf-8",
        )

        # Global scope aggregates both domains
        glob_res = build_analytics(domain="all", period="24h", gov_dir=gov_dir, nginx_log_dir=log_dir, anom_dir=anom_dir)
        self.assertEqual(glob_res["kpis"]["total_requests"], 3)
        self.assertEqual(glob_res["status_distribution"]["403"], 1)
        self.assertEqual(glob_res["status_distribution"]["5xx"], 1)
        self.assertAlmostEqual(glob_res["kpis"]["peak_ddos_score"], 68.5)
        self.assertEqual(len(glob_res["leaderboard"]), 2)

        # Domain-filtered scope isolates site-a.test only
        dom_res = build_analytics(domain="site-a.test", period="24h", gov_dir=gov_dir, nginx_log_dir=log_dir, anom_dir=anom_dir)
        self.assertEqual(dom_res["kpis"]["total_requests"], 2)
        self.assertEqual(dom_res["status_distribution"]["403"], 1)
        self.assertEqual(dom_res["status_distribution"]["5xx"], 0)
        self.assertEqual(dom_res["top_paths"][0]["path"] in ("/wp-login.php", "/pricing"), True)

    def test_cli_status_json(self) -> None:
        env = dict(os.environ)
        env["NEXVIA_AUTOPILOT_DIR"] = str(self.state_dir)
        proc = subprocess.run(
            [str(REPO_ROOT / "bin" / "v-autopilot"), "status", "json"],
            capture_output=True,
            text=True,
            env=env,
            timeout=15,
            check=False,
        )
        self.assertEqual(proc.returncode, 0, proc.stderr)
        data = json.loads(proc.stdout)
        self.assertIn("scores", data)
        self.assertIn("policy", data)
        self.assertEqual(data["scores"]["health_score"], 100)

    def test_anomaly_detector_ignores_low_volume_and_4xx_scanner_noise(self) -> None:
        fake_hestia = Path(self._tmp.name) / "hestia"
        dom_dir = fake_hestia / "data" / "anomalies" / "scan.test"
        dom_dir.mkdir(parents=True, exist_ok=True)
        now = int(time.time())
        base_rows = [
            {
                "timestamp": datetime.fromtimestamp(now - (i + 1) * 86400).strftime("%Y-%m-%dT%H:00:00"),
                "epoch": now - (i + 1) * 86400,
                "requests": 4,
                "error_4xx": 0,
                "error_5xx": 0,
                "error_rate": 0.0,
                "bandwidth_kb": 32.0,
                "unique_ips": 2,
            }
            for i in range(6)
        ]

        def run_detector(current_row: dict) -> list[dict]:
            (dom_dir / "metrics.json").write_text(json.dumps(base_rows + [current_row]), encoding="utf-8")
            alerts_p = dom_dir / "alerts.json"
            if alerts_p.exists():
                alerts_p.unlink()
            env = dict(os.environ)
            env["HESTIA"] = str(fake_hestia)
            proc = subprocess.run(
                ["bash", str(REPO_ROOT / "bin" / "v-detect-domain-anomalies"), "scan.test", "3.5"],
                capture_output=True,
                text=True,
                env=env,
                timeout=15,
                check=False,
            )
            self.assertEqual(proc.returncode, 0, proc.stderr)
            return json.loads(alerts_p.read_text(encoding="utf-8")) if alerts_p.exists() else []

        # 1) Micro-traffic drop (4 -> 1 with 100% 404) must NOT trigger alerts
        alerts_drop = run_detector({
            "timestamp": datetime.fromtimestamp(now).strftime("%Y-%m-%dT%H:00:00"),
            "epoch": now,
            "requests": 1,
            "error_4xx": 1,
            "error_5xx": 0,
            "error_rate": 100.0,
            "bandwidth_kb": 1.0,
            "unique_ips": 1,
        })
        self.assertEqual(alerts_drop, [])

        # 2) Single-bot 404 scanner burst (309 req, 301x 404, 0x 5xx, 1.1 MB) must NOT trigger alerts
        alerts_scan = run_detector({
            "timestamp": datetime.fromtimestamp(now).strftime("%Y-%m-%dT%H:00:00"),
            "epoch": now,
            "requests": 309,
            "error_4xx": 301,
            "error_5xx": 0,
            "error_rate": 97.41,
            "bandwidth_kb": 1168.0,
            "unique_ips": 7,
        })
        self.assertEqual(alerts_scan, [])

        # 3) Real 5xx outage (120 req, 45x 5xx) MUST trigger bounded Z-score alerts (not Z=93750!)
        alerts_5xx = run_detector({
            "timestamp": datetime.fromtimestamp(now).strftime("%Y-%m-%dT%H:00:00"),
            "epoch": now,
            "requests": 120,
            "error_4xx": 0,
            "error_5xx": 45,
            "error_rate": 37.5,
            "bandwidth_kb": 500.0,
            "unique_ips": 40,
        })
        metrics_flagged = {a["metric"] for a in alerts_5xx}
        self.assertIn("error_5xx", metrics_flagged)
        self.assertIn("error_rate", metrics_flagged)
        for a in alerts_5xx:
            self.assertLessEqual(a["z_score"], 99.9)

        # 4) Concentrated 1-IP 4xx scanner alongside 25 normal users must NOT alert
        alerts_conc = run_detector({
            "timestamp": datetime.fromtimestamp(now).strftime("%Y-%m-%dT%H:00:00"),
            "epoch": now,
            "requests": 659,
            "error_4xx": 569,
            "error_4xx_non403": 341,
            "error_5xx": 0,
            "error_rate": 86.34,
            "bandwidth_kb": 2270.4,
            "unique_ips": 25,
            "bot_requests": 0,
            "top_ip_requests": 570,
            "top3_ip_requests": 606,
            "top_ip_bandwidth_kb": 800.0,
            "err4_unique_ips": 2,
            "err4_top3_requests": 569,
            "status": {"200": 76, "301": 14, "302": 0, "403": 228, "404": 341, "500": 0, "502": 0, "503": 0},
        })
        self.assertEqual(alerts_conc, [])

        # 5) Bot crawler / single-actor 50MB bandwidth + 1322 requests (0x 5xx) must NOT alert
        alerts_bot = run_detector({
            "timestamp": datetime.fromtimestamp(now).strftime("%Y-%m-%dT%H:00:00"),
            "epoch": now,
            "requests": 1322,
            "error_4xx": 39,
            "error_4xx_non403": 38,
            "error_5xx": 0,
            "error_rate": 2.95,
            "bandwidth_kb": 51551.7,
            "unique_ips": 31,
            "bot_requests": 1153,
            "top_ip_requests": 231,
            "top3_ip_requests": 648,
            "top_ip_bandwidth_kb": 10050.0,
            "err4_unique_ips": 3,
            "err4_top3_requests": 39,
            "status": {"200": 1188, "301": 82, "302": 0, "403": 1, "404": 38, "500": 0, "502": 0, "503": 0},
        })
        self.assertEqual(alerts_bot, [])

        # 6) Internal admin opening quiet app (212 healthy 200 OK requests) must NOT alert
        alerts_admin = run_detector({
            "timestamp": datetime.fromtimestamp(now).strftime("%Y-%m-%dT%H:00:00"),
            "epoch": now,
            "requests": 212,
            "error_4xx": 2,
            "error_5xx": 0,
            "error_rate": 0.94,
            "bandwidth_kb": 1500.0,
            "unique_ips": 6,
            "top_ip_requests": 120,
            "top3_ip_requests": 207,
        })
        self.assertEqual(alerts_admin, [])

    def test_anomaly_detector_anti_flapping_and_correlator_auto_resolve(self) -> None:
        fake_hestia = Path(self._tmp.name) / "hestia_flap"
        dom_dir = fake_hestia / "data" / "anomalies" / "app.test"
        dom_dir.mkdir(parents=True, exist_ok=True)
        now = int(time.time())
        base_rows = [
            {
                "timestamp": datetime.fromtimestamp(now - (i + 1) * 3600).strftime("%Y-%m-%dT%H:00:00"),
                "epoch": now - (i + 1) * 3600,
                "requests": 80,
                "error_4xx": 0,
                "error_5xx": 0,
                "error_rate": 0.0,
                "bandwidth_kb": 500.0,
                "unique_ips": 20,
            }
            for i in range(30)
        ]
        env = dict(os.environ)
        env["HESTIA"] = str(fake_hestia)
        env["NEXVIA_AUTOPILOT_DIR"] = str(self.state_dir)

        def run_raw(rows: list[dict]) -> tuple[str, list[dict]]:
            (dom_dir / "metrics.json").write_text(json.dumps(rows), encoding="utf-8")
            proc = subprocess.run(
                ["bash", str(REPO_ROOT / "bin" / "v-detect-domain-anomalies"), "app.test"],
                capture_output=True,
                text=True,
                env=env,
                timeout=15,
                check=False,
            )
            self.assertEqual(proc.returncode, 0, proc.stderr)
            alerts_p = dom_dir / "alerts.json"
            return proc.stdout.strip(), json.loads(alerts_p.read_text(encoding="utf-8")) if alerts_p.exists() else []

        # Outage 1 -> fires critical alert and prints ANOMALY notification
        out1, alerts1 = run_raw(base_rows + [{
            "timestamp": datetime.fromtimestamp(now).strftime("%Y-%m-%dT%H:00:00"),
            "epoch": now,
            "requests": 100,
            "error_4xx": 0,
            "error_5xx": 40,
            "error_rate": 40.0,
            "bandwidth_kb": 400.0,
            "unique_ips": 25,
        }])
        self.assertIn("ANOMALY|", out1)
        self.assertTrue(any(a["metric"] == "error_5xx" and a["severity"] == "critical" for a in alerts1))

        # Correlator opens an active incident while alert is active
        old_hestia = os.environ.get("HESTIA")
        os.environ["HESTIA"] = str(fake_hestia)
        try:
            correlate_and_react(nginx_log_dir=Path(self._tmp.name) / "empty_logs", dry_run=False)
            from nexvia_autopilot.store import list_incidents
            active_inc = [i for i in list_incidents(active_only=True) if i["correlation_key"] == "anomaly_domain:app.test:error_5xx"]
            self.assertEqual(len(active_inc), 1)

            # Quiet hour -> resolves alert, and correlator auto-resolves the incident!
            out2, alerts2 = run_raw(base_rows + [{
                "timestamp": datetime.fromtimestamp(now).strftime("%Y-%m-%dT%H:00:00"),
                "epoch": now,
                "requests": 80,
                "error_4xx": 0,
                "error_5xx": 0,
                "error_rate": 0.0,
                "bandwidth_kb": 500.0,
                "unique_ips": 20,
            }])
            self.assertEqual(out2, "")
            self.assertTrue(all(a["resolved"] for a in alerts2))

            correlate_and_react(nginx_log_dir=Path(self._tmp.name) / "empty_logs", dry_run=False)
            active_inc_after = [i for i in list_incidents(active_only=True) if i["correlation_key"] == "anomaly_domain:app.test:error_5xx"]
            self.assertEqual(active_inc_after, [])
        finally:
            if old_hestia is None:
                os.environ.pop("HESTIA", None)
            else:
                os.environ["HESTIA"] = old_hestia

        # Flapping: another 5xx spike right after resolving MUST record alert but suppress repeat email
        out3, alerts3 = run_raw(base_rows + [{
            "timestamp": datetime.fromtimestamp(now).strftime("%Y-%m-%dT%H:00:00"),
            "epoch": now,
            "requests": 100,
            "error_4xx": 0,
            "error_5xx": 40,
            "error_rate": 40.0,
            "bandwidth_kb": 400.0,
            "unique_ips": 25,
        }])
        self.assertEqual(out3, "")
        self.assertTrue(any(a["metric"] == "error_5xx" and a["notified"] is False for a in alerts3))


if __name__ == "__main__":
    unittest.main()
