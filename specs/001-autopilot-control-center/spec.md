# Spec 001: Nexvia Smart Autopilot Control Center & Autonomous Engine Upgrades

**Beads Issue:** `NexviaCP-1go`  
**Status:** Approved & In Progress

## 1. Objective

Consolidate all 11 scattered NexviaCP smart/autonomous subsystems into a single deterministic, statistically rigorous **Smart Autopilot Engine** (`lib/nexvia-autopilot/` + `bin/v-autopilot`) and a unified **Autopilot Control Center** (`/list/autopilot/`) — with zero external LLM API dependencies, hybrid per-module autonomy, cross-module incident correlation, safety rails, approval queue, rollback, and fixes for all verified production bugs.

## 2. Core Design Decisions (User-Confirmed)

1. **Pure Local Smart Systems (No LLM):** All intelligence uses deterministic rules, robust seasonal statistics (median/MAD), Little's Law + host RAM budgeting, `EXPLAIN`-backed SQL inspection, Shannon entropy + signature malware/secret heuristics, hysteresis state machines, and cross-module correlation.
2. **Hybrid Per-Module Autonomy (4 Modes):**
   - Modes: `off` | `observe` | `approve` | `auto`
   - Default policy:
     - `healing`: `auto` (with 3-in-30m circuit breaker, timestamp-windowed log parsing, Docker container support, manual-stop respect)
     - `resources`: `auto` (with 85% host RAM budget ceiling, manual priority 1..5 preservation, TZ-aware log parsing)
     - `ddos`: `auto` (with TZ-aware offset reader, real Linux PSI parsing, targeted Cloudflare zone / local rate-limit fallback, attack_lock signal)
     - `anomalies`: `auto` (seasonal hour-of-day + weekday median/MAD robust Z-score, completed-hour window, quoted-status parsing)
     - `waf`: `approve` (auto-ban repeat 403/WAF offenders & mode escalations go to approval queue or auto when enabled)
     - `malware`: `approve` (scheduled scan auto, file quarantine -> approval queue with lossless backup & 1-click restore)
     - `db_optimizer`: `approve` (`EXPLAIN` + `information_schema.STATISTICS` analysis auto, online DDL `ALGORITHM=INPLACE, LOCK=NONE` -> approval queue)
     - `maintenance`: `approve` (CVE, AIDE, SSL, Heartbeat, domain expiry monitoring auto; patching/cleanup/re-baseline -> approval queue)
3. **Unified Control Center UI (`/list/autopilot/`):**
   - Tabs: `overview` (Health/Risk score, live module cards, cross-module correlation incidents, pending approval queue, rollback journal), `security` (DDoS Guard + WAF + Malware/Config + AIDE + CVE), `healing` (Self-Healing + Docker/App/Daemon radar + circuit breakers), `resources` (Smart Demand Engine + Host RAM budget + Services/Apps + DB `EXPLAIN` Optimizer), `anomalies` (Seasonal Anomaly Monitor + Acknowledge/Dismiss), `operations` (Health/SSL/Heartbeat + Maintenance + Unified Notifications).
   - Legacy routes (`/list/ai-healing/`, `/list/waf/`, `/list/anomalies/`, `/list/resources/`, `/list/health/`, `/list/cves/`, `/list/maintenance/`, `/list/notify/`) redirect on GET to `/list/autopilot/?tab=<section>` while preserving POST/AJAX backward compatibility.
   - Sidebar (`web/templates/includes/panel.php`) consolidates scattered smart items into a clean **Autopilot Center** entry with live status badge.

## 3. Critical Production Bugs Fixed

- `lib/nexvia-ddos-guard.py`: naive vs tz-aware datetime comparison, Linux PSI comma-vs-space parsing, full-file log reread, global zone sledgehammer.
- `lib/nexvia-demand-engine.py` & `bin/v-tune-sys-resources`: non-UTC timezone log drop, missing `$USER_DATA` in cron loop, host RAM budget cap, conflict with legacy `v-monitor-memory-pressure`, `ddos-guard.json` stale-check pollution.
- `bin/v-monitor-sys-healing` & `func/syshealth.sh`: duplicate cron lockless race, unconditional `kill -9`, `inactive` forced restart, unwindowed Nginx 502 & PHP-FPM `max_children` log grep, missing Docker monitoring, `syshealth.sh:152` dead check.
- `bin/v-collect-domain-metrics` & `bin/v-detect-domain-anomalies`: quoted Nginx status (`"200"`), partial-hour bias, non-seasonal Z-score.
- `bin/v-analyze-mysql-queries` & `bin/v-apply-mysql-index`: `EXPLAIN` + `STATISTICS` verification, JOIN column attribution, online DDL, DB identifier validation.
- `func/internal/malware_scanner.php` & `bin/v-scan-web-domain-config`: symlink confinement, non-PHP safe quarantine + restore, `.env.bak-*` self-trigger.
- `bin/v-check-domain-expirations`, `bin/v-run-sys-maintenance`, `bin/v-set-sys-heartbeat`: GET mutation, `$USER_DATA` loop, apt `-security` regex, cron `*/$minutes > 59`.
- `web/templates/pages/list_waf.php`: Stored XSS in `viewScanReport()`.
- `web/list/resources/index.php`: nonexistent `v-start-docker-app`/`v-stop-docker-app`, global `php-fpm` flush.
- `install/nexvia-apply-source.sh`: deploy `lib/` and `/etc/cron.d/nexvia-autopilot`.

## 4. Verification Plan

- Python `pytest` / `unittest` suite covering: policy & autonomy modes, offset TZ-aware log reader, DDoS scorer & PSI parser, Demand Engine TZ + host RAM budget + attack_lock, seasonal MAD anomaly detector, cross-module correlation engine, approval queue + rollback store, SQL EXPLAIN advisor.
- `php -l` on all modified/created PHP controllers & templates.
- `bash -n` on all modified/created `bin/v-*` and `install/nexvia-apply-source.sh`.
- `npm run build` for JS/CSS assets.
- `python3 tests/ci_security_audit.py` passing with 0 failures.
