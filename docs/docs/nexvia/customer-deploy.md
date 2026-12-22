---
title: Customer Deploys
description: Customers connect a domain and a git repository on the Deploy page; the panel builds, checks and publishes it, with automatic SSL, push-to-deploy, rollback and sandboxed Docker.
---

Customers publish their own sites on the **Deploy** page (`/list/deploy/`): add a domain, enter a GitHub repository, press deploy. Every later push is published through a webhook.

## What happens on a deploy

1. The branch is cloned as the customer. Private repositories need the customer's own access token; the server's `GITHUB_TOKEN` is never used.
2. The application type is detected: Node.js (Next.js, Nuxt, NestJS, Express...), static (Vite, React, Astro, plain HTML), PHP (Laravel, Symfony, CodeIgniter, WordPress), Python (Flask, FastAPI, Django), .NET (including solutions and Blazor WebAssembly), Docker. Go, Rust, Ruby and Java need a `Dockerfile`.
3. Dependencies are installed and the project is built as the customer, limited to 2 GB memory, 2 CPUs and 15 minutes. Two builds run at a time on the whole server (`DEPLOY_CONCURRENCY`), one per customer (`DEPLOY_PER_USER`).
4. A process based application is started next to the live one and must answer HTTP. Only then does nginx switch over.

If any step fails the live release keeps running and the page shows the reason and the log. The three newest releases are kept for rollback.

Docker releases are replaced in place: a failed build changes nothing, but if the new container does not start, the site is down until the previous one has been restored (usually seconds, at most about 90).

## Settings

| Setting                                                     | Default                                                                                          |
| ----------------------------------------------------------- | ------------------------------------------------------------------------------------------------ |
| Install, build and start command, root and output directory | detected                                                                                         |
| Node.js version                                             | from `package.json`, otherwise 22 (20, 22 and 24 are available)                                  |
| Environment variables                                       | the domain's `.env`, edited on the Deploy page; applied by the next deploy                       |
| Persistent folders                                          | files and folders that survive a deploy, such as `uploads`; Django keeps `db.sqlite3` by default |

Applications must listen on `$PORT`. Everything outside the persistent folders is replaced by each deploy.

## Domain and SSL

Adding a domain queues a certificate. It is requested as soon as public DNS leads to this server, whoever hosts the DNS, for the domain and for each alias that leads here too. Failed attempts are repeated with growing pauses. Set `AUTO_LE` to `no` to switch this off.

With `DNS_API_PROVIDER=cloudflare`, zones are created only for customers' own apex domains. A customer cannot add names inside a zone that belongs to the server or to someone else. To host such a name for a customer on purpose, run this as root:

```bash
CF_TRUSTED=yes v-add-web-domain USER DOMAIN
```

Zones and their owners are recorded in `$HESTIA/data/cloudflare-zones.conf`.

## Docker for customers

Off by default:

```bash
v-change-sys-config-value CUSTOMER_DOCKER yes
```

A `Dockerfile` or compose file in the repository is then built and started in a sandbox: no host paths, no privileged options, no host network, no extra capabilities, only a loopback port, and a memory limit per project (`CUSTOMER_DOCKER_MEMORY`, 1536 MB).

::: warning
Containers share the kernel of the server, and Docker volumes are not covered by the customer's disk quota. Enable this for customers you trust, and watch the free disk space.
:::

## Commands

| Command                                             | Purpose                       |
| --------------------------------------------------- | ----------------------------- |
| `v-save-web-domain-deploy USER DOMAIN`              | save settings (JSON on stdin) |
| `v-schedule-web-domain-deploy USER DOMAIN`          | deploy in the background      |
| `v-deploy-web-domain USER DOMAIN`                   | deploy and wait               |
| `v-rollback-web-domain-release USER DOMAIN RELEASE` | put an earlier release live   |
| `v-list-web-domain-deploy USER DOMAIN`              | settings, status and releases |
| `v-list-web-domain-deploy-log USER DOMAIN`          | log of the last deploy        |
| `v-delete-web-domain-deploy USER DOMAIN`            | disconnect the repository     |
| `v-check-web-domain-dns USER DOMAIN`                | does the domain lead here?    |

A connected domain has to be disconnected before it can be renamed or moved to another user.

## Backups

Account backups (`v-backup-user`) and incremental backups (`v-backup-user-restic`) contain the deploy settings, the live release, persistent folders, `.env`, the webhook secret and the volumes of customer Docker projects. Restoring brings the applications back up without a new deploy. Containers are paused for a moment while their volumes are copied.

Incremental backups are encrypted with a key per account, `$HESTIA/data/users/USER/restic.conf`. Keep a copy of these keys outside the server: without them the snapshots cannot be opened.
