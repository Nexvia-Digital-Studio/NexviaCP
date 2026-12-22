#!/bin/bash
# info: apply the NexviaCP fork source onto an installed Nexvia Control Panel
# options: [SRC_DIR] [FLAGS]
#
# example: bash install/nexvia-apply-source.sh /root/NexviaCP --docker --portainer --redis
#
# The base installer (hst-install-ubuntu.sh / hst-install-debian.sh) installs
# the upstream Hestia packages from apt.hestiacp.com because NexviaCP does not
# (yet) publish its own .deb repository. This script overlays the fork's own
# code (bin/, func/, web/, install/ + templates) onto /usr/local/hestia and
# re-runs the NexviaCP extension setup that the installer had to skip.
#
# Run it AS ROOT on the server, from inside the NexviaCP repository checkout,
# AFTER the base installer finished successfully.
#
# Flags:
#   --docker      enable Docker userns-remap hardening (v-add-sys-docker-hardening)
#   --portainer   install Portainer CE admin UI (implies --docker)
#   --redis       enable Redis object cache (v-add-sys-redis)
#   --memcached   enable Memcached object cache (v-add-sys-memcached)
#   --pga-sso     install the phpPgAdmin SSO bridge (needs PostgreSQL)
#   --skip-build  do not build web/js + web/css assets with npm

#----------------------------------------------------------#
#                Variables & Functions                      #
#----------------------------------------------------------#

HESTIA='/usr/local/hestia'
SRC_DIR="$(cd "$(dirname "$0")/.." && pwd)"
SKIP_BUILD='no'
RUN_DOCKER='no'
RUN_PORTAINER='no'
RUN_REDIS='no'
RUN_MEMCACHED='no'
RUN_PGA_SSO='no'

for arg in "$@"; do
	case "$arg" in
		--docker) RUN_DOCKER='yes' ;;
		--portainer) RUN_PORTAINER='yes' ;;
		--redis) RUN_REDIS='yes' ;;
		--memcached) RUN_MEMCACHED='yes' ;;
		--pga-sso) RUN_PGA_SSO='yes' ;;
		--skip-build) SKIP_BUILD='yes' ;;
		-*)
			echo "Unknown option: $arg"
			exit 1
			;;
		*) SRC_DIR="$(cd "$arg" && pwd)" ;;
	esac
done
[ "$RUN_PORTAINER" = 'yes' ] && RUN_DOCKER='yes'

fail() {
	echo "[!] ERROR: $1"
	exit 1
}

[ "x$(id -u)" = 'x0' ] || fail 'this script must be run as root'
[ -d "$SRC_DIR/bin" ] && [ -d "$SRC_DIR/web" ] || fail "$SRC_DIR does not look like the NexviaCP repository"
[ -d "$HESTIA" ] || fail "$HESTIA not found - run the base installer first"

echo "[*] Applying NexviaCP source from $SRC_DIR onto $HESTIA ..."

# The panel is this fork: upstream's "hestia" package would overwrite it on the
# next "apt upgrade". hestia-nginx and hestia-php keep getting updates.
printf 'Package: hestia\nPin: origin apt.hestiacp.com\nPin-Priority: -1\n' > /etc/apt/preferences.d/nexvia

# fail2ban must also start when a log file is missing (after a rotation).
if [ -f /etc/fail2ban/jail.local ]; then
	install -m 644 "$SRC_DIR/install/deb/fail2ban/nexvia-logs.conf" /etc/fail2ban/nexvia-logs.conf
	install -D -m 644 "$SRC_DIR/install/deb/fail2ban/nexvia-service.conf" /etc/systemd/system/fail2ban.service.d/nexvia.conf
	systemctl daemon-reload
	systemctl restart fail2ban || echo "[!] fail2ban could not be restarted"
fi

# Debian enables a daily "freshclam-once" next to the daemon that already updates
# hourly; the daemon holds the log file, so the daily run always fails.
if systemctl is-enabled --quiet clamav-freshclam.service 2> /dev/null \
	&& systemctl cat clamav-freshclam-once.timer > /dev/null 2>&1; then
	systemctl disable --now clamav-freshclam-once.timer clamav-freshclam-once.service > /dev/null 2>&1
	systemctl reset-failed clamav-freshclam-once.service 2> /dev/null
fi

# Older NexviaCP installers wrote Listen lines that collide with the ones of
# v-add-sys-ip, so Apache could not start.
if grep -qsx 'Listen 8443 https' /etc/apache2/ports.conf && grep -qs '^Listen .*:8443' /etc/apache2/conf.d/*.conf; then
	echo "# Powered by hestia" > /etc/apache2/ports.conf
	systemctl restart apache2 || echo "[!] apache2 could not be restarted, check: apache2ctl configtest"
fi

#----------------------------------------------------------#
#                 1. Build web UI assets                    #
#----------------------------------------------------------#
# The repository ships no pre-built web/js/dist or minified CSS, so the fork
# UI has to be compiled with npm before it is copied over the panel.
# Rebuild web assets whenever missing or older than web/js/src or web/css/src
NEEDS_UI_BUILD='no'
if [ ! -f "$SRC_DIR/web/js/dist/main.min.js" ] || [ ! -f "$SRC_DIR/web/css/nexvia-modern.min.css" ]; then
	NEEDS_UI_BUILD='yes'
elif [ -n "$(find "$SRC_DIR/web/js/src" "$SRC_DIR/web/css/src" -type f -newer "$SRC_DIR/web/js/dist/main.min.js" 2> /dev/null | head -n1)" ]; then
	NEEDS_UI_BUILD='yes'
fi
if [ "$SKIP_BUILD" != 'yes' ] && [ "$NEEDS_UI_BUILD" = 'yes' ]; then
	if ! command -v npm > /dev/null 2>&1; then
		echo "[ * ] npm not found, installing Node.js from distro repositories..."
		apt-get update -qq
		apt-get install -y -qq nodejs npm > /dev/null 2>&1 || fail 'could not install nodejs/npm (use --skip-build to proceed with upstream UI assets)'
	fi
	echo "[ * ] Building web UI assets (npm ci + npm run build)..."
	(
		cd "$SRC_DIR"
		npm ci --no-audit --no-fund > /dev/null 2>&1 || npm install --no-audit --no-fund > /dev/null 2>&1 || fail 'npm install failed'
		npm run build > /dev/null 2>&1 || fail 'npm run build failed'
	) || exit 1
	[ -f "$SRC_DIR/web/js/dist/main.min.js" ] || fail 'web asset build produced no output'
elif [ "$SKIP_BUILD" != 'yes' ]; then
	echo "[ * ] Web UI assets already built, skipping npm build."
fi

#----------------------------------------------------------#
#                 2. Overlay fork source                    #
#----------------------------------------------------------#
# New files instead of overwriting: bash reads a running script from disk
cp -a --remove-destination "$SRC_DIR/bin/." "$HESTIA/bin/"
cp -a "$SRC_DIR/func/." "$HESTIA/func/"
cp -a "$SRC_DIR/install/." "$HESTIA/install/"
cp -a "$SRC_DIR/web/." "$HESTIA/web/"
if [ -d "$SRC_DIR/lib" ]; then
	mkdir -p "$HESTIA/lib"
	cp -a "$SRC_DIR/lib/." "$HESTIA/lib/"
fi

# v-check-sys-nexvia-updates compares this with GitHub
git -c safe.directory='*' -C "$SRC_DIR" rev-parse HEAD > "$HESTIA/conf/nexvia-commit" 2> /dev/null \
	|| rm -f "$HESTIA/conf/nexvia-commit"

chown -R root:root "$HESTIA/bin" "$HESTIA/func" "$HESTIA/install" "$HESTIA/web"
[ -d "$HESTIA/lib" ] && chown -R root:root "$HESTIA/lib"
find "$HESTIA/bin" -type d -exec chmod 755 {} \;
find "$HESTIA/bin" -type f -exec chmod 755 {} \;
if [ -d "$HESTIA/lib" ]; then
	find "$HESTIA/lib" -type d -exec chmod 755 {} \;
	find "$HESTIA/lib" -type f -exec chmod 644 {} \;
	find "$HESTIA/lib" -maxdepth 1 -name '*.py' -exec chmod 755 {} \;
fi
find "$HESTIA/func" -type d -exec chmod 755 {} \;
find "$HESTIA/func" -type f -exec chmod 644 {} \;
find "$HESTIA/install" -type d -exec chmod 755 {} \;
find "$HESTIA/install" -type f -exec chmod 644 {} \;
find "$HESTIA/install" -name '*.sh' -exec chmod 755 {} \;
find "$HESTIA/web" -type d -exec chmod 755 {} \;
find "$HESTIA/web" -type f -exec chmod 644 {} \;
# mail-wrapper.php is executed by v-restart-* via sudo, it MUST stay executable
chmod 755 "$HESTIA/web/inc/mail-wrapper.php" 2> /dev/null || true

# Deploy unified Autopilot cron orchestrator (replaces scattered overlapping crons)
if [ -d "/etc/cron.d" ] && [ -f "$SRC_DIR/install/deb/cron.d/nexvia-autopilot" ]; then
	cp -f "$SRC_DIR/install/deb/cron.d/nexvia-autopilot" /etc/cron.d/nexvia-autopilot
	chown root:root /etc/cron.d/nexvia-autopilot
	chmod 644 /etc/cron.d/nexvia-autopilot
	# Remove deprecated overlapping individual crons now coordinated by nexvia-autopilot
	rm -f /etc/cron.d/nexvia-ddos-guard /etc/cron.d/nexvia-resource-governance /etc/cron.d/nexvia-healing 2> /dev/null || true
fi

# Mailboxes may only send as domains of their own account
exim_conf='/etc/exim4/exim4.conf.template'
if [ -f "$exim_conf" ]; then
	cp -p "$exim_conf" "$exim_conf.nexvia-old"
	if python3 "$HESTIA/lib/nexvia-exim-sender-check.py" "$exim_conf"; then
		if exim4 -bV -C "$exim_conf" > /dev/null 2>&1; then
			systemctl restart exim4
		else
			cp -p "$exim_conf.nexvia-old" "$exim_conf"
			echo "[!] exim: sender check could not be added, configuration left unchanged"
		fi
	fi
fi

# Tools of the customer deploy engine (missing on servers installed earlier) and the
# PHP extensions Laravel's default database and external PostgreSQL need. Installing
# an extension can pull every package of that PHP version to a new release; that is
# the administrator's decision, so such a package is only reported here.
wanted_pkgs=''
command -v rsync > /dev/null 2>&1 || wanted_pkgs="$wanted_pkgs rsync"
python3 -c 'import ensurepip' > /dev/null 2>&1 || wanted_pkgs="$wanted_pkgs python3-venv"
for fpm in /usr/sbin/php-fpm[0-9]*; do
	ver=${fpm#/usr/sbin/php-fpm}
	for ext in sqlite3 pgsql; do
		[ -x "$fpm" ] && ! dpkg -s "php$ver-$ext" > /dev/null 2>&1 && wanted_pkgs="$wanted_pkgs php$ver-$ext"
	done
done
[ -z "$wanted_pkgs" ] || apt-get update -qq > /dev/null 2>&1
for pkg in $wanted_pkgs; do
	# "Inst name [installed version] (new version)" is an upgrade
	if plan=$(apt-get install -s "$pkg" 2> /dev/null) && ! grep -qE '^(Remv|Inst [^ ]+ \[)' <<< "$plan"; then
		DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "$pkg" > /dev/null 2>&1 && continue
	fi
	echo "[!] $pkg is missing and was not installed (it would upgrade other packages): apt-get install $pkg"
done

# Cron job behind automatic SSL (no-op when it exists)
"$HESTIA/bin/v-add-cron-letsencrypt-job" > /dev/null 2>&1 || true

#----------------------------------------------------------#
#                 3. Refresh runtime templates              #
#----------------------------------------------------------#
# Copy the fork's nginx/apache/dns templates into the live template store so
# the node-js / dotnet / websocket / docker-ui templates show up in the panel
# for BOTH stacks (nginx as proxy, and nginx + php-fpm as web server).
mkdir -p "$HESTIA/data/templates"
cp -rf "$HESTIA/install/deb/templates/." "$HESTIA/data/templates/"
cp -rf "$HESTIA/install/common/templates/web/." "$HESTIA/data/templates/web/" 2> /dev/null || true
cp -rf "$HESTIA/install/common/templates/dns/." "$HESTIA/data/templates/dns/" 2> /dev/null || true
chown -R root:root "$HESTIA/data/templates"
find "$HESTIA/data/templates" -type d -exec chmod 755 {} \;
find "$HESTIA/data/templates" -type f ! -name '*.sh' -exec chmod 644 {} \;
find "$HESTIA/data/templates" -type f -name '*.sh' -exec chmod 755 {} \;

#----------------------------------------------------------#
#             4. Enforce fork branding config               #
#----------------------------------------------------------#
# The base installer lays down the upstream .deb, whose postinst writes
# APP_NAME='Hestia Control Panel' into hestia.conf. syshealth only adds the
# key when missing, so the stale upstream brand would otherwise survive and
# show up in the browser title and outgoing mail.
if [ -f "$HESTIA/conf/hestia.conf" ]; then
	"$HESTIA/bin/v-change-sys-config-value" "APP_NAME" "Nexvia Control Panel" || true
	"$HESTIA/bin/v-change-sys-config-value" "VERSION" "2.1.0" || true
fi

# Sync default package templates (with 10GB quota default)
mkdir -p "$HESTIA/data/packages"
cp -rf "$HESTIA/install/common/packages/." "$HESTIA/data/packages/" 2> /dev/null || true

#----------------------------------------------------------#
#             4.5 Ensure File Manager & branding sync       #
#----------------------------------------------------------#
if [ ! -d "$HESTIA/web/fm" ] || [ ! -f "$HESTIA/web/fm/configuration.php" ]; then
	echo "[*] Installing NexviaCP File Manager..."
	"$HESTIA/bin/v-add-sys-filemanager" || echo "[!] File manager setup reported an issue (continuing)"
fi
if [ -d "$HESTIA/web/fm" ]; then
	cp -f "$HESTIA/install/deb/filemanager/filegator/configuration.php" "$HESTIA/web/fm/configuration.php" 2> /dev/null || true
	chown root:root "$HESTIA/web/fm/configuration.php" 2> /dev/null || true
	chmod 644 "$HESTIA/web/fm/configuration.php" 2> /dev/null || true
	chown -R hestiaweb:hestiaweb "$HESTIA/web/fm/private" 2> /dev/null || true
fi

# Sync Dovecot config
if [ -d "/etc/dovecot/conf.d" ]; then
	DOVECOT_VER=$(dovecot --version 2> /dev/null | cut -d. -f1,2)
	[ "$DOVECOT_VER" = "2.4" ] || DOVECOT_VER="2.3"
	# shellcheck source=/usr/local/hestia/func/dovecot.sh
	source "$HESTIA/func/dovecot.sh"
	sync_dovecot_conf "$HESTIA/install/common/dovecot/$DOVECOT_VER/conf.d"
fi

# Hestia 1.10.10 security sync: tighten smtp_relay.conf permissions & upgrade PMA/PGA SSO to HMAC-SHA256
if [ -f "/etc/exim4/smtp_relay.conf" ]; then
	chmod 640 /etc/exim4/smtp_relay.conf 2> /dev/null || true
fi
for sso_pair in \
	"/usr/share/phpmyadmin/hestia-sso.php|$HESTIA/install/deb/phpmyadmin/hestia-sso.php|PHPMYADMIN_KEY" \
	"/usr/share/phppgadmin/hestia-sso.php|$HESTIA/install/deb/pga/hestia-sso.php|PGA_SSO_KEY"; do
	IFS='|' read -r live_sso tpl_sso key_const <<< "$sso_pair"
	if [ -f "$live_sso" ] && [ -f "$tpl_sso" ] && grep -q "password_verify" "$live_sso" 2> /dev/null; then
		python3 - "$live_sso" "$tpl_sso" "$key_const" << 'PYSSO'
import re, sys
live_p, tpl_p, key_const = sys.argv[1], sys.argv[2], sys.argv[3]
live = open(live_p, encoding="utf-8").read()
tpl = open(tpl_p, encoding="utf-8").read()
for name in (key_const, "API_HOST_NAME", "API_HESTIA_PORT", "API_KEY"):
    m = re.search(rf'define\(\s*"{re.escape(name)}"\s*,\s*"([^"]*)"\s*\)', live)
    if m:
        tpl = tpl.replace(f"%{name}%", m.group(1))
open(live_p, "w", encoding="utf-8").write(tpl)
PYSSO
		chmod 640 "$live_sso" 2> /dev/null || true
	fi
done

# Sync domain expiry defaults for existing domains
if [ -x "$HESTIA/bin/v-check-domain-expirations" ]; then
	"$HESTIA/bin/v-check-domain-expirations" "sync_defaults" || true
fi

#----------------------------------------------------------#
#       4.7 Panel performance tuning (nginx & php-fpm)     #
#----------------------------------------------------------#
# 1) Static asset caching for /css, /js, /webfonts, /images (versioned via ?v=...)
PANEL_NGINX_CONF="$HESTIA/nginx/conf/nginx.conf"
if [ -f "$PANEL_NGINX_CONF" ] && ! grep -q '\^/(css|js|webfonts|images)/' "$PANEL_NGINX_CONF" 2> /dev/null; then
	cp -f "$PANEL_NGINX_CONF" "${PANEL_NGINX_CONF}.perf.bak"
	python3 - "$PANEL_NGINX_CONF" << 'PYNGX'
import sys
p = sys.argv[1]
txt = open(p, encoding="utf-8").read()
anchor = "\t\tlocation / {"
snippet = (
    "\t\t# Cache static panel UI assets (versioned via ?v=...)\n"
    "\t\tlocation ~* ^/(css|js|webfonts|images)/.+\\.(css|js|woff2?|ttf|eot|svg|png|jpe?g|gif|webp|ico)$ {\n"
    "\t\t\texpires 7d;\n"
    "\t\t\tadd_header Cache-Control \"public, max-age=604800\";\n"
    "\t\t\tadd_header X-Content-Type-Options nosniff;\n"
    "\t\t\tadd_header X-Frame-Options SAMEORIGIN;\n"
    "\t\t\taccess_log off;\n"
    "\t\t}\n\n"
)
if anchor in txt:
    txt = txt.replace(anchor, snippet + anchor, 1)
    open(p, "w", encoding="utf-8").write(txt)
PYNGX
	if [ -x "$HESTIA/nginx/sbin/hestia-nginx" ] && ! "$HESTIA/nginx/sbin/hestia-nginx" -t -c "$PANEL_NGINX_CONF" > /dev/null 2>&1; then
		mv -f "${PANEL_NGINX_CONF}.perf.bak" "$PANEL_NGINX_CONF"
		echo "[!] Rolled back panel nginx static-cache patch after config test failure"
	else
		rm -f "${PANEL_NGINX_CONF}.perf.bak"
	fi
fi

# 2) Keep warm PHP-FPM workers instead of killing workers after 10s idle
PANEL_FPM_CONF="$HESTIA/php/etc/php-fpm.conf"
if [ -f "$PANEL_FPM_CONF" ] && grep -qE '^pm\s*=\s*ondemand' "$PANEL_FPM_CONF" 2> /dev/null; then
	cp -f "$PANEL_FPM_CONF" "${PANEL_FPM_CONF}.perf.bak"
	python3 - "$PANEL_FPM_CONF" << 'PYFPM'
import re, sys
p = sys.argv[1]
txt = open(p, encoding="utf-8").read()
txt = re.sub(r'^pm\s*=\s*ondemand\b.*$', 'pm = dynamic', txt, flags=re.M)
txt = re.sub(r'^pm\.max_children\s*=\s*\d+.*$', 'pm.max_children = 8\npm.start_servers = 2\npm.min_spare_servers = 1\npm.max_spare_servers = 3', txt, flags=re.M)
txt = re.sub(r'^pm\.process_idle_timeout\s*=.*$\n?', '', txt, flags=re.M)
open(p, "w", encoding="utf-8").write(txt)
PYFPM
	if [ -x "$HESTIA/php/sbin/hestia-php" ] && ! "$HESTIA/php/sbin/hestia-php" -t -y "$PANEL_FPM_CONF" > /dev/null 2>&1; then
		mv -f "${PANEL_FPM_CONF}.perf.bak" "$PANEL_FPM_CONF"
		echo "[!] Rolled back panel php-fpm worker patch after config test failure"
	else
		rm -f "${PANEL_FPM_CONF}.perf.bak"
	fi
fi

# 3) Enable OPcache + realpath cache in panel php.ini
PANEL_PHP_INI="$HESTIA/php/lib/php.ini"
if [ -f "$PANEL_PHP_INI" ] && ! grep -qE '^\s*opcache\.enable\s*=\s*1' "$PANEL_PHP_INI" 2> /dev/null; then
	cat >> "$PANEL_PHP_INI" << 'PHPPERF'

; NexviaCP panel performance tuning
[PHP]
realpath_cache_size = 4096k
realpath_cache_ttl = 120
[opcache]
opcache.enable=1
opcache.memory_consumption=64
opcache.interned_strings_buffer=8
opcache.max_accelerated_files=4000
opcache.validate_timestamps=1
opcache.revalidate_freq=2
PHPPERF
fi

# Guide and "nexvia" command for administrators and the coding agents they connect
install -m 755 "$SRC_DIR/install/common/agent/nexvia" /usr/local/bin/nexvia
agent_dir="$HESTIA/install/common/agent"
while IFS=: read -r name _ uid _ _ home shell; do
	[ "$uid" -eq 0 ] || [ "$uid" -ge 1000 ] || continue
	[[ "$shell" == *bash ]] && [ -d "$home" ] || continue
	# Administrators only: accounts that may run everything through sudo
	[ "$uid" -eq 0 ] || sudo -l -U "$name" 2> /dev/null | grep -q 'NOPASSWD: ALL$' || continue
	# Files that exist already belong to their owner and are left alone
	for target in AGENTS.md CLAUDE.md GEMINI.md .codex/AGENTS.md .claude/CLAUDE.md .gemini/GEMINI.md; do
		[ -d "$(dirname "$home/$target")" ] && [ ! -e "$home/$target" ] && [ ! -L "$home/$target" ] \
			&& ln -s "$agent_dir/AGENTS.md" "$home/$target" && chown -h "$name:" "$home/$target"
	done
	if [ -f "$home/.bashrc" ] && ! grep -q 'agent/hint.sh' "$home/.bashrc"; then
		# First line: the default .bashrc returns early for "ssh host command"
		sed -i "1i [ -r $agent_dir/hint.sh ] \&\& . $agent_dir/hint.sh # NexviaCP" "$home/.bashrc"
	fi
done < /etc/passwd

# The AIDE check compares changed panel files with this source tree
mkdir -p "$HESTIA/data/aide"
echo "$SRC_DIR" > "$HESTIA/data/aide/source"

# PHP libraries of the panel, when composer.lock changed. They are installed in a
# folder of their own and take the place of the running ones only when they load.
update_panel_libraries() {
	local lib="$HESTIA/web/inc" php="$HESTIA/php/bin/php" admin composer stage
	cmp -s "$lib/composer.lock" "$lib/vendor/.nexvia-lock" && return 0
	admin=$(sed -n "s/^ROOT_USER='\(.*\)'$/\1/p" "$HESTIA/conf/hestia.conf")
	admin=${admin:-admin}
	composer=$(getent passwd "$admin" | cut -d: -f6)/.composer/composer
	[ -d "$lib/vendor" ] && [ -f "$composer" ] || return 1

	echo "[*] Updating the PHP libraries of the panel..."
	stage=$(mktemp -d "$HESTIA/.libraries.XXXXXX") || return 1
	cp "$lib/composer.json" "$lib/composer.lock" "$stage/"
	chown -R "$admin:" "$stage"
	if ! runuser -u "$admin" -- env HOME="$stage" COMPOSER_HOME="$stage/.composer" timeout 300 \
		"$php" "$composer" --quiet --no-interaction --no-dev --no-scripts --no-plugins --working-dir="$stage" install \
		|| ! chown -R -h root:root "$stage/vendor" || ! chmod -R u=rwX,go=rX "$stage/vendor" \
		|| [ "$("$php" -r 'require $argv[1]; echo (new Symfony\Component\HtmlSanitizer\HtmlSanitizer(new Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig()))->sanitize("ok"), (int) class_exists("PHPMailer\\PHPMailer\\PHPMailer"), (int) class_exists("RobThree\\Auth\\TwoFactorAuth");' "$stage/vendor/autoload.php" 2> /dev/null)" != 'ok11' ]; then
		rm -rf "${stage:?}"
		return 1
	fi
	cp "$lib/composer.lock" "$stage/vendor/.nexvia-lock"
	mv "$lib/vendor" "$stage/previous" && mv "$stage/vendor" "$lib/vendor" || {
		[ -d "$lib/vendor" ] || mv "$stage/previous" "$lib/vendor"
		return 1
	}
	rm -rf "${stage:?}"
}
update_panel_libraries || echo "[!] PHP libraries of the panel were not updated, the installed ones stay in use"

#----------------------------------------------------------#
#                 5. Restart the panel                      #
#----------------------------------------------------------#
systemctl restart hestia || fail 'could not restart hestia service'
echo "[+] NexviaCP source applied and the panel restarted."

#----------------------------------------------------------#
#        6. Optional NexviaCP extension services            #
#----------------------------------------------------------#
# These run the dedicated bin/ scripts that the base installer could not
# call (the upstream .deb does not contain them).
if [ "$RUN_REDIS" = 'yes' ]; then
	echo "[*] Enabling Redis object cache..."
	"$HESTIA/bin/v-add-sys-redis" || echo "[!] Redis setup reported an issue (continuing)"
fi
if [ "$RUN_MEMCACHED" = 'yes' ]; then
	echo "[*] Enabling Memcached object cache..."
	"$HESTIA/bin/v-add-sys-memcached" || echo "[!] Memcached setup reported an issue (continuing)"
fi
if [ "$RUN_DOCKER" = 'yes' ]; then
	echo "[*] Enabling Docker userns-remap hardening..."
	"$HESTIA/bin/v-add-sys-docker-hardening" || echo "[!] Docker hardening reported an issue (continuing)"
fi
if [ "$RUN_PORTAINER" = 'yes' ]; then
	echo "[*] Installing Portainer CE (admin-only, locked to 127.0.0.1)..."
	"$HESTIA/bin/v-add-sys-portainer" || echo "[!] Portainer setup reported an issue (continuing)"
fi
if [ "$RUN_PGA_SSO" = 'yes' ] && [ -x "$HESTIA/bin/v-add-sys-pga-sso" ]; then
	"$HESTIA/bin/v-add-sys-pga-sso" || true
fi

echo ""
echo "[+] Done. Login at your panel URL and verify:"
echo "    - Server Settings, the WEB template list (node-js / dotnet / websocket / docker-ui)"
echo "    - add a test domain + v-add-web-domain-app for a Node.js backend"
echo "    - v-change-web-domain-cgroup for per-site RAM/CPU limits"
exit 0
