# Çalışma notları

## Bulgular (K = kod okumasında, T = testte doğrulandı)

1. K — İlk Node/.NET deploy'u 502: `v-deploy-github-repo` şablonu port atanmadan önce uyguluyor
   (`%app_port%` → 9), port atandıktan sonra vhost yeniden üretilmiyor.
2. K — `find -type f -exec chmod 644` node_modules içindeki çalıştırılabilirleri bozuyor
   (`v-update-web-domain-git`, `v-deploy-github-repo`, `v-add-web-domain-git`).
3. K — `v-update-web-domain-git`: bağımlılık kurmadan `npm run build`; hatalar `|| true` ile yutuluyor,
   bozuk build "SUCCESS" görünüyor.
4. K — Uygulama birimi `IPAddressDeny=any`: uygulama dış API/uzak DB'ye çıkamaz.
5. K — Domain webhook'u (`deploy.php`) node/docker vhost'unda çalışamaz; ayrıca müşteri yetkisiyle
   çalıştığı için servisi yeniden başlatamaz.
6. K — `/add/web/` "Uygulama tipi" seçimi POST'ta hiç okunmuyor.
7. K — `web/list/web/index.php` `a-Za-z` regex'i geçersiz; Docker uygulama adı boş kalıyor.
8. K — `.env` yönetimi, GitHub sihirbazı ve Docker yalnızca admin'e açık.

## Kararlar

- Commit/push yok; canlı sunucuya dokunulmuyor. Test: yerel izole container `nexvia-ci`.
- Neon kod, Helium araştırma; docker sandbox + inceleme + test ana oturumda.

## Helium raporu (domain/SSL) — kodda doğrulananlar

9. KRİTİK — `v-process-auto-le-queue` 4. parametreye `yes` (MAIL) geçiyor; web sertifikası hiç istenmiyor.
10. KRİTİK — Otomatik SSL yalnız Cloudflare modunda kuyruğa giriyor; harici DNS'li müşteri SSL alamıyor.
11. KRİTİK — `v-update-sys-queue letsencrypt` cron'u temiz kurulumda yok.
12. KRİTİK — Müşteri `x.<bizim-zone>` ekleyip silince o addaki tüm CF kayıtları (MX/TXT dahil) siliniyor.
13. ORTA — Çözülmeyen `www` tüm sertifikayı engelliyor.
14. BAKILACAK — git'te 100644 olan bin scriptleri: `nexvia-apply-source.sh` chmod 755 yapıyor; .deb yolu ayrıca kontrol edilecek.
15. BAKILACAK — `CF_ZONE_ID`/`CF_ACCOUNT_ID` tüm kullanıcı oturumlarına yükleniyor; default paket WEB_DOMAINS=1.

## Dağıtım (Gemini Neon = kod, Helium = araştırma)

- Neon-1 (motor) ve Neon-3 (domain/CF/SSL) iptal edildi: önemli kodu ana oturum yazdı. Neon-2 panel sayfası (bitti, incelendi). Helium domain araştırması (bitti).
- Ana oturum: `lib/nexvia_deploy.py`, `func/cloudflare.sh`, `func/auto-ssl.sh`, yaşam döngüsü, eski git betikleri, `lib/nexvia-customer-compose.py`, `func/customer-docker.sh`, `bin/v-*-web-domain-docker`, test ortamı, inceleme

## Test ortamı

- Container `nexvia-ci`; Docker Desktop tmpfs'i ACL desteklemediği için `/run/php` ayrı volume (panel hatası değil).

## Ana oturumda ek bulgular (hepsi düzeltildi)

16. `v-add-web-domain` GIT_DEPLOY_SECRET'i web.conf satırı oluşmadan yazıyordu; secret kaydolmuyordu.
17. Domain silinince/askıya alınınca uygulama birimi çalışmaya devam ediyordu.
18. `CUSTOMER_DOCKER` `v-list-sys-config` çıktısında yoktu; panel müşteriye Docker seçeneğini hiç göstermezdi.
19. `rsync` ve `python3-venv` kurulum listesinde yoktu.
20. `v-delete-remote-dns-record-cloudflare` token'ı argv'de taşıyordu; `CF_ZONE_ID` yedeği kaydı yanlış zone'a yazabiliyordu.
21. PHP/node-js şablonu sırası: eski `v-deploy-github-repo` akışı da artık önce portu alıyor.

## Test sonuçları (T, container `nexvia-ci`, Ubuntu 24.04 arm64)

- Motor: HTML, Vite, Node, Next.js 15, PHP+composer, Flask gerçek npm/pip/composer ile yayınlandı.
- Hatalı build / çöken sürüm / webhook / rollback sırasında 283 istekten 283'ü 200.
- Docker sandbox: Dockerfile, compose+Postgres, rollback, 3 kaçış denemesi reddedildi.
- Cloudflare + otomatik SSL: sahte API ve sahte DNS ile; gerçek Let's Encrypt ve gerçek Cloudflare denenmedi.
- Panel: gerçek müşteri oturumuyla HTTP üzerinden domain ekle, .env, kaydet, yayınla, webhook.

## Bilinen sınırlar

- Docker sürüm değişimi yerinde yapılır; yeni konteyner açılmazsa eskisi dönene kadar kesinti olur.
- Docker volume'leri disk kotasına girmez, çekirdek paylaşılır; bu yüzden `CUSTOMER_DOCKER` varsayılan kapalı.
- Varsayılan paket 1 domain veriyor (WEB_DOMAINS=1).
- restic anahtarı (`data/users/U/restic.conf`) kaybolursa o müşterinin artımlı yedekleri açılamaz; anahtarlar sunucu dışında saklanmalı.
- Gece Docker yedeği varsayılan olarak yalnız ayarları alır; admin Docker uygulamalarının volume verisi için `v-backup-docker-apps yes` gerekir.

## İkinci tur: teknolojiler, mail, kaynak, yedek (22-23 Aralık 2026)

Ortam: `nexvia-ng` (yalnız nginx) ve `nexvia-ap` (Apache+nginx+mail+DNS), gerçek kurulum betiğiyle kuruldu.

### Kurulum ve web sunucusu (düzeltildi)

22. `ports.conf` içindeki `Listen 8080/8443`, `v-add-sys-ip` ile çakışıyordu; Apache açılmıyor, kurulum rc=20 ile bitiyordu.
23. `apt upgrade` paneli üst akım `hestia` 1.10.11 ile değiştiriyordu; apt pin eklendi.
24. Uygulama şablonları `%web_port%` dinliyordu; Apache+nginx sunucuda her nginx reload hata veriyordu.
25. PHP kurulumunda sqlite3 ve pgsql eklentileri yoktu.

### Dağıtım motoru (düzeltildi)

26. Laravel: `.env`, SQLite, migrate, storage bağlantısı yoktu. Symfony: `var/cache` mutlak yol taşıyordu.
27. Django: SQLite ve yüklenen dosyalar her sürümde sıfırlanıyordu. Kalıcı klasör ayarı (`PERSIST`) eklendi.
28. .NET: çözüm dosyası, birden çok proje, sürüm uyuşmazlığı ve Blazor WASM desteklenmiyordu.
29. Aynı anda iki dağıtım aynı portu alabiliyordu; bir sitede başka müşterinin uygulaması görünüyordu.
30. nginx reload sessizce başarısız olunca dağıtım başarılı görünüyordu.
31. Tek müşteri tüm derleme sırasını doldurabiliyordu (`DEPLOY_PER_USER`, varsayılan 1).

### Yedekleme (düzeltildi)

32. Dağıtım ayarı, sürümler, webhook anahtarı ve müşteri Docker volume'leri yedeğe girmiyordu.
33. `v-backup-user-restic`: depo tanımlı değilken yedeği sunucunun köküne yazıp başarılı diyordu.
34. restic hedefi değişince veya ilk bağlantı başarısız olunca sonraki tüm yedekler hata veriyordu.
35. `/home/U/backup` içindeki parola özeti dosyası müşterinin kendi oturumundan okunabiliyordu.
36. Tam restic geri yüklemesi `cp -r"` yazım hatası yüzünden eksikti; geri yükleme sonrası nginx.conf müşteriye yazılabilir kalıyordu.
37. `v-backup-nightly`, repoda olmayan `v-backup-docker-apps` betiğini çağırıyordu.

### Mail ve kaynak (düzeltildi)

38. Bir müşteri kutusu başka müşterinin domaini adına mail gönderebiliyordu.
39. `v-update-web-domain-cgroup` PHP'ye `memory_limit=-1` yazıyor, uygulama sınırlarını kaldırıyordu.
40. Eski GitHub akışı, PR önizlemesi ve admin Docker domaini Apache+nginx sunucuda `node-js`/`docker-app` şablonunu bulamıyor, yine de "SUCCESS" diyordu. `set_app_template` (func/domain.sh) eklendi.
41. Log döndürmeden sonra sunucu yeniden başlarsa `exim4/mainlog` olmadığı için fail2ban hiç açılmıyordu.

### Son test sonuçları

| Test                                                                                                                               | nginx-only                         | Apache+nginx                                            |
| ---------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------- | ------------------------------------------------------- |
| Teknolojiler (Laravel, Symfony, WordPress, CI4, Django, FastAPI, .NET, Next, Nuxt, Astro, SvelteKit, NestJS, Angular, monorepo...) | 28/28                              | aynı set; nuxt, angular, reactr, yarn1 hariç            |
| Motor (deploy, deploy2)                                                                                                            | önceki turda geçti                 | 19/19, 35/35                                            |
| Müşteri Docker'ı (d3)                                                                                                              | önceki turda geçti                 | 12/12                                                   |
| Cloudflare + otomatik SSL (sahte API)                                                                                              | önceki turda geçti                 | 20/20                                                   |
| Tar yedek, hesap sil, geri yükle                                                                                                   | 16/16                              | 19/19 (mail, DNS, DKIM dahil)                           |
| restic yedek, hesap sil, geri yükle                                                                                                | 18/18                              | denenmedi                                               |
| Veri kalıcılığı, geri alma, dolu disk                                                                                              | 17/17                              | denenmedi                                               |
| Askıya alma, servis yeniden başlatma, log döndürme                                                                                 | denenmedi                          | 35/35                                                   |
| Sunucu yeniden başlatma                                                                                                            | siteler, veritabanı, Docker kalktı | siteler ve mail kalktı                                  |
| Mail gönderen denetimi                                                                                                             | -                                  | 5/5                                                     |
| CPU/RAM sınırı                                                                                                                     | -                                  | %100 CPU, 1 GB RAM sınırı tuttu; diğer site etkilenmedi |

Denenmeyenler: gerçek Let's Encrypt, gerçek Cloudflare, bulut yedek yükleme, disk kotası, sayfaların tarayıcı görünümü.

## Sunucuya bağlanan ajanlar, webhook ve AIDE (22 Aralık 2026)

42. Ajanlar ilk komutta takılıyordu: `sudo v-...` sunucuda "command not found" veriyor. Tek giriş komutu `nexvia` eklendi (rehber, harita, kontrol, ara, `v-...`). Rehber yönetici hesaplarına `AGENTS.md`/`CLAUDE.md`/`GEMINI.md` olarak bağlanır, bağlantıda stderr'e tek satır ipucu yazılır.
43. Webhook push kaybediyordu: 15 saniyelik bekleme ikinci push'u 429 ile reddediyordu, çalışan başka bir yayın varken gelen push atlanıyordu ve arka plandaki Docker derlemesi kilidi derleme bitene kadar tutuyordu. Şimdi her repo için bir çalışma sırada bekler. Test: 5 art arda push, 2 çalışma, son commit yayında.
44. Mail SSL'i elle kurulan tek adımdı. `v-add-mail-domain` artık `mail:DOMAIN` olarak otomatik SSL sırasına yazar; `mail` ve `webmail` buraya gelince sertifika alınır.
45. AIDE bütün diski izliyordu, referans hiç ilerlemiyordu, paket ve panel güncellemeleri de sayılıyordu (195 bin "değişiklik"). Kendi ayarı ve veritabanı var; yalnızca açıklanamayan değişiklik bir kez bildirilir. Test: 81 paket değişikliği sayılmadı, 6 saldırı izinin altısı bulundu, gönderilemeyen mail ertesi çalışmada tekrarlandı.
46. Bilinen sınır: PAM dosyalarını yeniden yazan bir paket (`/etc/pam.d/common-*`) bildirilir. Bilerek böyle, giriş ayarı sessizce değişmemeli.
47. PHP 8.1–8.4 için `sqlite3` ve `pgsql` eklentileri canlıya kuruldu (75 paket; siteler PHP 8.5'te, etkilenmedi). Kurulum AIDE'nin `ucf` ile kurulan PHP ayarlarını açıklanamayan saydığını gösterdi; `ucf` kaydındaki ve paketteki haliyle aynı olan dosyalar artık sayılmıyor.
