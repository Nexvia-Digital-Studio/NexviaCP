---
title: Notifications & Ops Tooling
description: Notification channels, heartbeats, certificate checks, maintenance runs, CVE scanning, log search, mail queue control, AIDE, metrics, API protection and remote server commands.
---

This page collects the day-2 operations commands added by NexviaCP: alert routing, health heartbeats and certificate checks, one-pass maintenance, CVE scanning, log search, exim queue control, AIDE file-integrity monitoring, Prometheus-style metrics, API protection and an SSH remote-server registry. Most of these also have dedicated panel pages.

## Notification channels

```bash
v-set-sys-notify-channel NAME TYPE TARGET [EVENTS]
v-set-sys-notify-channel ops-telegram telegram "123456789:AAH4g9...x@987654321"
v-set-sys-notify-channel ops-hook webhook "https://example.com/hook" "healing,anomaly"

v-list-sys-notify-channels json
v-delete-sys-notify-channel ops-telegram
```

Send a message to one channel or all of them:

```bash
v-notify-sys-channel 'MESSAGE' [CHANNEL | all] [TITLE]
v-notify-sys-channel "Disk usage critical" all "NexviaCP Alert"
```

## Health: heartbeat and certificates

```bash
v-set-sys-heartbeat URL [DAKIKA] | delete
v-set-sys-heartbeat "https://hc-ping.com/0f9f5b7e-5b0d-4c2a-9a1b-7d0e6c9f2a3d" 10

v-ping-sys-heartbeat [status] # send a manual ping (or a failure signal)

v-check-sys-certs [FORMAT] # SSL expiry for all web domains + the panel
```

The heartbeat is healthchecks.io-style dead-man switching: if the server stops pinging the URL, your external monitor raises the alarm.

## Maintenance and CVEs

```bash
v-run-sys-maintenance [--security-updates] [json | plain]
v-run-sys-maintenance --security-updates plain

v-list-sys-maintenance [FORMAT] # last report and recent history

v-check-sys-cves [--update] [FORMAT]
v-check-sys-cves --update shell
```

`v-check-sys-cves` reports pending OS security updates (CVE exposure) and saves a report; `--update` applies them.

## Log search

```bash
v-search-sys-logs PATTERN [USER] [DOMAIN] [TYPE] [LIMIT] [FORMAT]
v-search-sys-logs 'upstream timed out' admin example.com access 100 json
```

Fixed-string search across web domain access/error logs with user/domain filters.

## Mail queue (exim)

```bash
v-list-mail-queue json

v-ctrl-mail-queue ACTION ID | all
v-ctrl-mail-queue retry 19tVDi-0006gA-Ne
v-ctrl-mail-queue remove all
v-ctrl-mail-queue flush
```

## AIDE file-integrity monitoring

```bash
v-add-sys-aide           # install + build baseline + install cron
v-add-sys-aide reinit    # accept the current state as the new baseline
v-add-sys-aide --remove  # stop monitoring (AIDE stays installed)
v-run-sys-aide-check     # run a check and store the report
v-list-sys-aide [FORMAT] # status of the last check
```

The check runs daily at 03:40 (`/etc/cron.d/nexvia-aide`) with its own configuration, `/etc/aide/nexvia.conf`. It watches programs, `/etc`, `/boot`, systemd units, SSH keys, root's cron jobs and the panel's code. Customer sites, containers, logs, certificates and per-domain configuration are not watched.

A change is **explained** when the file is identical to the one in an installed Debian package or in the NexviaCP source tree that was applied last. Only unexplained changes are mailed, with their file names. After the mail was accepted the current state becomes the new baseline, so a change is reported once. If the mail fails, the next run reports it again.

Changes you make by hand (for example in `/etc/ssh`) are reported the next morning. This is intended. Debian's own whole-disk check (`dailyaidecheck.timer`) is switched off.

## Server overview for administrators and coding agents

```bash
nexvia                # guide: rules, new customer, DNS, deployment, SSL, mail
nexvia harita         # domain → user, repository, last webhook, SSL (v-list-sys-map)
nexvia kontrol DOMAIN # DNS, SSL, deployment and mail check (v-check-domain-setup)
nexvia ara WORD       # find a panel command
nexvia v-COMMAND ...  # run a panel command as root
```

`install/nexvia-apply-source.sh` installs the command and links the guide (`install/common/agent/AGENTS.md`) as `AGENTS.md`, `CLAUDE.md` and `GEMINI.md` into the home directories of the accounts with full sudo rights. Existing files are kept. Those accounts also see a one-line hint on stderr when they connect; `touch ~/.nexvia-sessiz` switches it off.

## Metrics

```bash
v-list-sys-metrics [FORMAT]
v-list-sys-metrics prometheus
```

Exports system and panel metrics as JSON or Prometheus text for your scraper.

## API protection and audit

```bash
v-set-sys-api-rate-limit 300        # per-key requests per 60s window
v-list-sys-api-stats [json | shell] # rate limit status + usage counters

v-list-sys-audit-log [LINES] [FORMAT]
```

`v-list-sys-audit-log` shows recent login/auth and API events from the system auth log.

## Remote servers (SSH, key-only)

```bash
v-add-remote-server NAME HOST [PORT] [USER] [KEY] [NOTE]
v-add-remote-server web1 203.0.113.10 22 root /root/.ssh/id_ed25519 "primary web node"

v-list-remote-servers json
v-check-remote-server web1        # test SSH connectivity
v-run-remote-server web1 'uptime' # run a command over SSH
v-delete-remote-server web1
```

Key-only authentication — passwords are never stored for remote servers.

## Panel pages

Most groups have a dedicated admin page: **Notifications** (`/list/notify/`), **Health** (`/list/health/`), **CVEs** (`/list/cves/`), **Log search** (`/list/log-search/`), **Mail queue** (`/list/mail_queue/`), **Maintenance** (`/list/maintenance/`), **API audit** (`/list/api-audit/`) and **Servers** (`/list/servers/`).
