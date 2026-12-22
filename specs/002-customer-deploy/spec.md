# 002 — Müşteri Deploy (Vercel benzeri akış)

Hedef: normal müşteri panelden domain bağlar, GitHub deposu bağlar, site derlenip yayına
çıkar, push ile güncellenir; Docker deposu da çalışır. Bozuk build canlı siteyi asla düşürmez.

## Ortak kurallar

- Bash scriptleri mevcut `bin/v-*` iskeletini izler (check_args, is_format_valid, is_object_valid,
  is_object_unsuspended, check_hestia_demo_mode, log_event). `domain_idn` tanımlı olmalı.
- Müşteri kodu/komutu **asla root çalışmaz**. Root, müşteri ev dizininde symlink izlemez
  (`is_user_path_nosymlink`, `user_exec`).
- Token/secret argv'ye, loga veya ev dizinine yazılmaz; stdin veya env ile taşınır.
- Sunucunun GITHUB_TOKEN'ı müşteri akışında **asla** kullanılmaz.
- Docker/sistem genelini etkileyen hiçbir şey müşteri girdisiyle değişmez.
- Commit atma. Şu dosyalara dokunma (başka iş sürüyor): `bin/v-send-sys-notification`,
  `lib/nexvia_autopilot/cli.py`, `bin/v-check-sys-domains`, `bin/v-nexmail-provision`,
  `*mail-abuse*`, `web/list/nexmail`, `list_nexmail.php`.

## Durum dizini (root:root 700)

`$HESTIA/data/users/$user/deploy/$domain/`

- `deploy.conf` : REPO BRANCH APP_TYPE ROOT_DIR INSTALL_CMD BUILD_CMD START_CMD OUTPUT_DIR NODE_VERSION PORT
  (değerler doğrulanmış, tek tırnaklı; `source` edilmez, `parse` edilir)
- `token` (600, yalnız müşterinin kendi PAT'i)
- `status.json` : {"state":"idle|queued|building|live|failed","step":"clone|install|build|start|switch|done",
  "release":"<YYYYmmddHHMMSS>","commit":"","message":"","trigger":"","started":0,"finished":0,"type":"",
  "error":"kısa Türkçe açıklama","live_release":""}
- `deploy.log` : son deploy çıktısı (en çok 2 MB)
- `lock` : flock

## Sürümler

`/home/$user/web/$domain/app/releases/<release>/` (sahibi müşteri; `app` dizinini root açar).
Ortam kaynağı tek dosya: `public_html/.env`; her derlemeden önce sürüme kopyalanır.
En yeni 5 sürüm + canlı sürüm tutulur.

## CLI sözleşmesi

| Komut                                                    | Sorumlu | Açıklama                                                                                                                                   |
| -------------------------------------------------------- | ------- | ------------------------------------------------------------------------------------------------------------------------------------------ |
| `v-save-web-domain-deploy USER DOMAIN`                   | motor   | stdin JSON: repo, branch, token (boş=koru, "-"=sil), app_type, root_dir, install_cmd, build_cmd, start_cmd, output_dir, node_version, port |
| `v-schedule-web-domain-deploy USER DOMAIN [TRIGGER]`     | motor   | state=queued, arka planda worker; hemen döner                                                                                              |
| `v-deploy-web-domain USER DOMAIN [TRIGGER]`              | motor   | ön planda deploy                                                                                                                           |
| `v-rollback-web-domain-release USER DOMAIN RELEASE`      | motor   | derlemeden eski sürüme döner                                                                                                               |
| `v-list-web-domain-deploy USER DOMAIN [json]`            | motor   | conf + status + releases[] + HAS_TOKEN + WEBHOOK_SECRET (token değeri asla)                                                                |
| `v-list-web-domain-deploy-log USER DOMAIN [LINES]`       | motor   | log kuyruğu                                                                                                                                |
| `v-delete-web-domain-deploy USER DOMAIN`                 | motor   | bağlantıyı ve uygulamayı kaldırır, domain düz siteye döner                                                                                 |
| `v-check-web-domain-webhook DOMAIN SIGNATURE DELIVERY`   | motor   | stdin payload; HMAC'i root tarafında doğrular, dal eşleşirse schedule eder                                                                 |
| `v-add-sys-node MAJOR`                                   | motor   | 20/22/24; nodejs.org + SHASUMS256 → `/opt/nexvia/node/<major>`                                                                             |
| `v-check-web-domain-dns USER DOMAIN json`                | motor   | {"domain","expected":[ip],"resolved":[ip],"points_here":bool,"cloudflare":bool,"ssl":bool,"message"}                                       |
| `v-deploy-web-domain-docker USER DOMAIN SRC_DIR RELEASE` | docker  | derle+doğrula+başlat; stdout'ta son satır `PORT=<n>`; hata kodu ≠0 ise canlı sürüm aynen durur                                             |
| `v-delete-web-domain-docker USER DOMAIN [volumes]`       | docker  | yığını kaldırır                                                                                                                            |

APP_TYPE: `auto|node|static|php|dotnet|python|docker`. `auto`: Dockerfile/compose → docker (yalnız
`CUSTOMER_DOCKER=yes` iken), değilse nexvia-repo-scan.py.

## Akış

clone (müşteri olarak, askpass) → tür → install → build (`systemd-run --wait --pipe`, User=müşteri,
MemoryMax=2G, CPUQuota=200%, RuntimeMaxSec=900, TasksMax=512) → geçici portta deneme + HTTP/TCP
sağlık kontrolü → canlıya alma → sağlık → eski sürüm temizliği. Herhangi bir adım başarısızsa state=failed,
canlı sürüm değişmez.

## Webhook

`https://<panel-host>/webhook/deploy/?domain=<domain>`, secret = GIT_DEPLOY_SECRET. Panelde çalışır çünkü
node/docker vhost'larında PHP yok; `deploy.php` orada 404 verir. Eski `deploy.php` PHP sitelerde çalışmayı sürdürür.
