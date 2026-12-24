# NexviaCP sunucu rehberi (insanlar ve ajanlar için)

Bu sunucuyu NexviaCP yönetir (HestiaCP çatalı). nginx, PHP-FPM, MariaDB, exim/dovecot ve Docker
çalışır; DNS Cloudflare'dedir. **Bir işe başlamadan önce ilgili bölümü okuyun, komutu tahmin etmeyin.**

```bash
nexvia                # bu rehber
nexvia harita         # hangi domain hangi kullanıcıda, hangi repo/dal, son webhook, SSL
nexvia kontrol DOMAIN # DNS + SSL + yayın + mail kontrolü; eksik olanın düzeltme komutunu yazar
nexvia ara KELİME     # panel komutu bul
nexvia v-KOMUT --help # komutun parametreleri
nexvia v-KOMUT ...    # komutu root olarak çalıştır
```

`sudo v-...` çalışmaz ("command not found"): `nexvia v-...` kullanın. Dışarıdan: `ssh panel 'nexvia harita'`.

## 1. Değişmez kurallar

1. **Yayın webhook ile olur.** Push → GitHub webhook → panel siteyi günceller. Deploy için GitHub Actions
   workflow'u, SSH anahtarı, cron veya `git pull` betiği **eklemeyin**. Repoda bilerek bırakılmış bir
   workflow varsa ona da dokunmayın.
2. **Kod repoda değişir, sunucuda değil.** Her yayın `git reset --hard` yapar; sunucuda düzenlenen dosya kaybolur.
3. **Ayar panel komutuyla değişir.** `/etc/nginx/conf.d`, PHP havuzları, exim/dovecot domain dosyaları ve
   `/usr/local/hestia/data` elle düzenlenmez; panel üzerlerine yazar.
4. **Panelin kendi kodu** `/usr/local/hestia` altında düzenlenmez (bölüm 8).
5. **Başka müşteriye dokunmayın.** Önce `nexvia harita` ile sahibini bulun. Yalnızca istenen domainde çalışın.
6. **Silme, askıya alma, geri yükleme, paket yükseltme ve yeniden başlatma** için önce kullanıcıdan onay alın.
   Silmeden önce yedek alın: `nexvia v-backup-user KULLANICI no`.
7. **Gizli bilgileri yazdırmayın**: token, parola, webhook secret, `.env`. Commit'e veya sohbete koymayın.
   `hestia.conf` dosyasını ekrana basmayın.
8. **Müşteriye Docker açılmaz** ve varsayılan paket değiştirilmez. Docker uygulamalarını yalnızca yönetici kurar.
9. İş bitince `nexvia kontrol DOMAIN` çalıştırın ve sonucu olduğu gibi bildirin. "EKSİK" varken "tamam" demeyin.

## 2. Yeni müşteri + domain + mail

```bash
# 1) Hesap (standart müşteri paketi: kurumsal). Parolayı kullanıcıya bir kez, güvenli yoldan verin.
PW=$(openssl rand -hex 12)
nexvia v-add-user KULLANICI "$PW" musteri@ornek.com kurumsal "Müşteri Adı"

# 2) Domain. Kendiliğinden olanlar: Cloudflare zone, A ve www kayıtları, SSL sırası
nexvia v-add-web-domain KULLANICI ornek.com

# 3) Mail. Kendiliğinden olanlar: MX, SPF, DKIM, DMARC, mail ve webmail kayıtları, mail SSL sırası
nexvia v-add-mail-domain KULLANICI ornek.com
nexvia v-add-mail-account KULLANICI ornek.com info "$(openssl rand -hex 10)"

# 4) Eksikleri ve registrar'a girilecek nameserver'ları göster
nexvia kontrol ornek.com
```

5. `kontrol` çıktısındaki **nameserver'ları domain firmasına girmek domain sahibinin işidir**. Kullanıcıya iletin.
6. Zone `active` olunca (dakikalar–24 saat) SSL kendiliğinden kurulur; 5 dakikada bir denenir. Elle beklemeyin,
   Cloudflare bulutunu kapatıp açmayın.

Paketler: `baslangic` ve `default` (1 site, 5 mail), `kurumsal` (2 site, 6 mail), `standart` (5 site, 25 mail).
Müşteriye `sinirsiz` veya `system` vermeyin. Güncel sınırlar: `nexvia v-list-user-package PAKET`.
Paket değiştirme: `nexvia v-change-user-package KULLANICI PAKET`.

## 3. DNS

- DNS yalnızca Cloudflare'dedir. **`v-add-domain` ve `v-add-dns-*` kullanmayın**; yerel DNS kapalıdır, hiçbir işe yaramaz.
- Durum ve atanan nameserver'lar: `nexvia v-check-remote-dns-domain-cloudflare DOMAIN`

| İhtiyaç                                  | Komut                                                                                                                           |
| ---------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------- |
| Ana domain kaydını (A) onar              | `nexvia v-add-remote-dns-host-cloudflare DOMAIN`                                                                                |
| www veya ek ad                           | `nexvia v-add-web-domain-alias KULLANICI DOMAIN www.DOMAIN`, sonra `nexvia v-add-remote-dns-alias-cloudflare DOMAIN www.DOMAIN` |
| Mail kayıtlarını onar                    | `nexvia v-add-remote-dns-mail-cloudflare KULLANICI DOMAIN`                                                                      |
| Alt domain (aynı kullanıcı)              | `nexvia v-add-web-domain KULLANICI alt.DOMAIN`                                                                                  |
| Alt domain, ana domain başka kullanıcıda | Kullanıcı onayıyla: `CF_TRUSTED=yes nexvia v-add-web-domain KULLANICI alt.DOMAIN`                                               |

- `mail` kaydı her zaman gri buluttur (DNS only); turuncu olursa IMAP/SMTP çalışmaz.
- Bu Cloudflare hesabında olmayan domainler vardır. Onlarda A kaydını domain sahibi kendi DNS'ine girer.
- Domain başka yerde mail kullanıyorsa (Google, Yandex) `v-add-mail-domain` **çalıştırmayın**: MX kaydını değiştirir.

## 4. GitHub'dan yayın

Akış: push → `https://PANEL/webhook/github/` → `v-sync-github-repos REPO` → o repoya bağlı **bütün** siteler, demolar ve
Docker uygulamaları güncellenir. Art arda gelen push'lar kaybolmaz; en son commit yayınlanır.

**Siteyi bağla** (düz HTML/PHP veya derlenen proje):

```bash
nexvia v-add-web-domain-git KULLANICI DOMAIN https://github.com/ORG/REPO.git main yes # yes: sunucunun org token'ı
```

Node, Python, Laravel gibi derleme veya sürekli süreç isteyen projeler için panelde **Web → site → Yayınla** sayfası
kullanılır (`v-save-web-domain-deploy`, `v-deploy-web-domain`). Bu sayfanın webhook adresi ve secret'ı siteye özeldir ve
aynı sayfada yazar.

**Repoya webhook ekle** (her repoda bir kez). Kendi bilgisayarınızdan, secret ekrana düşmeden:

```bash
ssh panel 'nexvia v-list-webhook-secret' | tr -d '\n' | jq -Rs \
	'{name:"web",active:true,events:["push"],config:{url:"https://PANEL/webhook/github/",content_type:"json",secret:.,insecure_ssl:"0"}}' \
	| gh api repos/ORG/REPO/hooks --input - --jq .id
```

Sitelerin `public_html` klasöründeki `deploy.php` panelin eski alıcısıdır; GitHub'a o adresi yazmayın, dosyayı repoya eklemeyin.

`PANEL` adresi `nexvia harita` çıktısının ilk satırındadır. Önce var mı bakın: `gh api repos/ORG/REPO/hooks --jq '.[].config.url'`.

| İhtiyaç                           | Komut                                                                                                             |
| --------------------------------- | ----------------------------------------------------------------------------------------------------------------- |
| Şimdi yayınla                     | `nexvia v-update-web-domain-git KULLANICI DOMAIN`                                                                 |
| Bir repoya bağlı her şeyi yayınla | `nexvia v-sync-github-repos REPO`                                                                                 |
| Kayıt                             | `sudo tail -50 /var/log/hestia/github-webhook.log`                                                                |
| Ortam değişkeni                   | `nexvia v-set-web-domain-env KULLANICI DOMAIN ANAHTAR DEĞER`                                                      |
| Önceki sürüme dön                 | `nexvia v-list-web-domain-deploys KULLANICI DOMAIN`, sonra `nexvia v-rollback-web-domain-deploy KULLANICI DOMAIN` |

**Push yaptım, site değişmedi** — sırayla: `nexvia kontrol DOMAIN` (webhook ve commit satırları) → doğru dala mı push
edildi (`harita`) → GitHub'da webhook'un "Recent Deliveries" sekmesi → webhook kaydı → Cloudflare önbelleği.

## 5. Docker uygulamaları (yalnızca yönetici)

```bash
nexvia v-list-docker-apps
nexvia v-add-docker-app AD https://github.com/ORG/REPO.git main docker-compose.prod.yml
nexvia v-add-docker-app-domain AD DOMAIN SERVIS:PORT KULLANICI
nexvia v-save-docker-app-env AD < .env # değerleri komut satırına yazmayın
nexvia v-update-docker-app AD          # push zaten bunu yapar; arka planda sürer
nexvia v-list-docker-app AD            # STATE: deploying | running | failed
nexvia v-list-docker-app-logs AD SERVIS 100
```

`docker compose up/down` elle çalıştırılmaz: panelin port ayarı ve kesintisiz geçişi bozulur. `docker volume rm`,
`docker system prune` yasaktır; veritabanları volume'dadır. Yayın kaydı: `/usr/local/hestia/data/docker-apps/AD/deploy.log`.

## 6. SSL

Otomatiktir. Elle yalnızca `nexvia kontrol` DNS'i TAMAM gösterirken:

```bash
nexvia v-add-letsencrypt-domain KULLANICI DOMAIN www.DOMAIN # site
nexvia v-add-letsencrypt-domain KULLANICI DOMAIN '' yes     # mail + webmail
```

DNS buraya gelmeden denemeyin; Let's Encrypt art arda hatada bekletir. Cloudflare SSL modu `Full (strict)` olmalıdır;
sonsuz yönlendirme (`ERR_TOO_MANY_REDIRECTS`) neredeyse her zaman `Flexible` moddandır. certbot'u elle çalıştırmayın.

## 7. Sık işler

| İş                                     | Komut                                                                                                          |
| -------------------------------------- | -------------------------------------------------------------------------------------------------------------- |
| Site hata / erişim kaydı               | `nexvia v-list-web-domain-errorlog KULLANICI DOMAIN 50` · `...-accesslog ...`                                  |
| PHP sürümü                             | `nexvia v-list-web-templates-backend`, sonra `nexvia v-change-web-domain-backend-tpl KULLANICI DOMAIN PHP-8_4` |
| Veritabanı                             | `nexvia v-add-database KULLANICI AD DBKULLANICI PAROLA` (adların başına `KULLANICI_` eklenir)                  |
| Mail parolası                          | `nexvia v-change-mail-account-password KULLANICI DOMAIN HESAP PAROLA`                                          |
| Mail kuyruğu                           | `nexvia v-list-mail-queue json`                                                                                |
| Zamanlanmış iş                         | `nexvia v-add-cron-job KULLANICI DAK SAAT GÜN AY HAFTAGÜNÜ 'KOMUT'`                                            |
| Yedek al / listele                     | `nexvia v-backup-user KULLANICI no` · `nexvia v-list-user-backups KULLANICI`                                   |
| Geri yükle (onay ister, üzerine yazar) | `nexvia v-restore-user KULLANICI YEDEK.tar`                                                                    |

Gece yedeği kendiliğinden çalışır; dosyalar `/backup` altındadır.

Mail istemcisi: IMAP `mail.DOMAIN` 993 SSL, SMTP `mail.DOMAIN` 465 SSL veya 587 STARTTLS, kullanıcı adı tam mail
adresi. Webmail: `https://webmail.DOMAIN`.

Posta kutusuna giriş gerçekten çalışıyor mu (parola ekrana ve geçmişe düşmez):

```bash
read -rsp 'Parola: ' P
(
	printf 'a1 LOGIN "%s" "%s"\r\na2 LOGOUT\r\n' HESAP@DOMAIN "$P"
	sleep 2
) \
	| timeout 8 openssl s_client -quiet -connect 127.0.0.1:993 2> /dev/null | grep -E '^a1'
unset P # "Logged in" beklenir
```

**"Yapım aşamasında" sayfası** (repo henüz yokken; repoya bağlı sitede yapmayın): `index.html` dosyasını koyun,
sahibini düzeltin, DNS'i beklemeden deneyin. Repo bağlanınca bu sayfanın yerini repo alır.

```bash
sudo install -o KULLANICI -g KULLANICI -m 644 index.html /home/KULLANICI/web/DOMAIN/public_html/index.html
curl -s --resolve DOMAIN:80:SUNUCU_IP http://DOMAIN/ | grep -i '<title>'
```

## 8. Panelin kendisini güncellemek

NexviaCP reposunda değiştir → test → `main`'e push → sunucuda:

```bash
sudo bash -c 'cd /root/NexviaCP && git pull --ff-only && bash install/nexvia-apply-source.sh .'
```

Derlenmiş CSS/JS git'te yoktur; script değişen arayüzü kendisi derler. `web/css`, `web/js/dist` içine elle dosya kopyalamayın:
sonraki güncelleme üzerine yazar. Script durursa panel dosyaları değişmemiştir; hatayı giderip yeniden çalıştırın.

`apt upgrade`'i kendiliğinizden çalıştırmayın. Uygulamadan sonra `nexvia harita` ve birkaç `nexvia kontrol` ile doğrulayın.
Bu rehber de aynı repodadır: `install/common/agent/AGENTS.md`. Eksik veya yanlış bulursanız orada düzeltin.

## 9. Dosya değişikliği uyarısı (AIDE)

Her gece 03:40'ta sistem dosyaları kontrol edilir. Paket ve panel güncellemeleri sayılmaz; mail yalnızca **açıklanamayan**
değişiklik için gelir ve bir kez gelir. `/etc`, `/usr/local/bin`, cron veya SSH anahtarı değiştirdiyseniz ertesi
gün mailde görünmesi normaldir; kullanıcıya önceden söyleyin. Durum: `nexvia v-list-sys-aide`.
