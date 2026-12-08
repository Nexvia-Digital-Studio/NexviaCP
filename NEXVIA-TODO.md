# NexviaCP — Düzeltme ve Özellik Listesi (Güncellendi: 08.12.2026)

## ✅ Tamamlanan Maddeler (Repoda Çözüldü)

- [x] **1. `v-change-sys-port` env bug'ı** — `hestia.conf` source edildikten sonra `NGINX_CONFIG` hesaplanıyor.
- [x] **2. `v-add-mail-account` / Dovecot 2.4 dalı** — `$HOMEDIR/$user` + `userdb_quota_storage_size` uyumlu.
- [x] **3. CF MX içerik kontrolü** — `v-add-remote-dns-mail-cloudflare` içerik bazlı kontrol ediyor.
- [x] **4. SPF birleştirme** — `cf_sync_spf_record` mevcut SPF kaydını birleştiriyor.
- [x] **5. Mail LE sonrası nginx reload** — `v-add-letsencrypt-domain` sonunda proxy/web/mail reload yapıyor.
- [x] **6. `v-add-cron-sys-healing`** — `/etc/cron.d/nexvia-healing` sistem cron dosyasına yazıyor.
- [x] **7. `v-list-sys-config` named uyarısı** — `command -v named` varlık kontrolü eklendi.
- [x] **8–9. CF Zone NS bildirimi & Zone durumu ekranı** — `v-add-remote-dns-host-cloudflare` bildirim atıyor, `edit/web` sayfasında `v-check-remote-dns-domain-cloudflare` kontrolü çalışıyor.
- [x] **10. Apex algılama (2 parçalı TLD)** — `v-add-remote-dns-host-cloudflare` artık `.com.tr`/`.co.uk` vb. 2 parçalı uzantılarda derin subdomainlere yanlış `www.` CNAME eklemiyor.
- [x] **11–12. Dovecot 2.4 config & `10-mail.conf`** — `nexvia-apply-source.sh` Dovecot 2.4 configini kopyalıyor, göreli `mail/%{user|domain}/%{user|username}` yolu kullanılıyor.
- [x] **13. Script BOM temizliği** — `bin/` altında BOM yok.
- [x] **14. E-posta alanı Türkçe/ASCII-dışı karakter koruması** — `validate_ascii_email()` ile kullanıcı & mail formlarında Türkçe karakterler punycode'a bozulmadan engelleniyor.
- [x] **15. Çift bildirim engelleme** — `v-send-sys-notification` içine 15 sn deduplication kilidi eklendi.
- [x] **16. Add Web DNS kutusu** — `DNS_SYSTEM=no` iken gizleniyor.
- [x] **18. Admin genel bakış** — `is_admin_overview()` + `list_records_for_all_users` WEB & MAIL listelerinde aktif.
- [x] **19, 25, 26. File Manager otomatik & `/home/<user>/web` jail** — `v-update-sys-nexvia` ve `configuration.php` şablonu senkron.
- [x] **20. Default paket 10 GB kota** — `install/common/packages/default.pkg` içinde `DISK_QUOTA='10000'`.
- [x] **22. Sürüm etiketi tutarlılığı** — Ortak `NEXVIA_VERSION` (`v2.2.0`) hem footer hem Updates sayfasında gösteriliyor.
- [x] **23. `"no restart failed"` bildirim konusu** — `v-restart-dns` artık `DNS_SYSTEM='no'` iken sessizce çıkıyor.
- [x] **24. Edit Web gelişmiş bölümleri** — Normal kullanıcıya gizli, admin'e açık.
- [x] **27 (Statik/PHP). Derlemeli & veritabanlı demolar** — `--build`/`--dist`, `--db`/`--install` oto-algılama tamam.
- [x] **17. Domain eklenince otomatik LE kuyruğu** — `v-add-web-domain` Cloudflare modunda `auto-le.queue` kuyruğuna ekler; `v-process-auto-le-queue` zone `active` olunca Let's Encrypt sertifikasını otomatik çıkarır.
- [x] **21. Kullanıcı bazlı bulut yedekleme** — `v-backup-cloud-sync` kullanıcı bazlı izole `cloud-backup.conf` (`show-config` / `configure-file`) destekler; `/list/cloud-backup/` artık normal kullanıcılara da kendi bulutlarıyla açık.
- [x] **27 (Runtime). SSR / .NET / Docker demoları (`--engine=docker`)** — `v-add-demo-site --engine=docker [--port=PORT]` ile izole loopback Docker konteyner demoları (otomatik Node/Next/.NET Dockerfile üretimi + güvenlik preflight + panel formu) aktif.
- [x] **28. Admin Müşteri Kimlik & Erişim Kartı** — `/list/user/` üzerinden kullanıcının panel, web, mail, DB bilgilerini tek pencerede görme, panel/mail şifresini anında sıfırlama ve müşteriye tek tıkla kopyalanabilir özet üretme.
- [x] **29. Genel Panel UI/UX Modernizasyonu** — Tüm sayfalar, butonlar, animasyonlar, RRD/istatistik/kaynak ekranları, toast geri bildirimleri ve `⌘K` hızlı komut paleti.

## 🎉 Kalan Açık TODO Yok — Tüm Maddeler Tamamlandı!

## Geçmiş bug kayıtları / dersler

- Port değişimi (1. maddede) yarım kaldı; sudo env HESTIA=... ile tamamlandı.
- NexviaCP markalaştırması hiç uygulanmamıştı (nexvia-apply-source.sh çalıştırılmamış),
  panel "Hestia Control Panel" diyordu — script çalıştırılınca düzeldi.
- Sunucu /etc/hosts'unda panel hostname'i 127.0.0.1'e bağlı → sunucu içinden Cloudflare
  testleri `--resolve <cf-ip>` ile yapılmalı.
- Domain yeni CF hesabına taşınınca (kimora/phil → eric/reza) istemci tarafında negatif DNS
  önbelleği: tarayıcıda DNS_PROBE_POSSIBLE. Sunucu tarafı hep sağlamdı; flushdns + 1.1.1.1 çözdü.
- netcup SCP varsayılanı: outgoing SMTP (25/465/587) DROP kuralları — mail gönderimini
  tamamen kilitliyordu; SCP Firewall Policies'ten "netcup Mail block" silinerek açıldı.
- PTR: SCP → sunucu → Network → IPv4 → Reverse DNS = mail.nexviastudio.com (yapıldı,
  yayını bekleniyor — yayına girmezse Gmail spam riski yüksek).
- "Firewall Policies" sayfasına kural girilmez: yanlış DROP = sunucu kilidi.
- anilarimguvende.com Google Workspace'te (info@ kutusu gerçek); CF zone'u API ile açıldı,
  MX=smtp.google.com + SPF=google eklendi, finley/monroe NS Squarespace'te manuel giriliyor.
