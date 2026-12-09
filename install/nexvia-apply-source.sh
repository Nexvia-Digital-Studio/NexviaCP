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
	)
	[ -f "$SRC_DIR/web/js/dist/main.min.js" ] || fail 'web asset build produced no output'
elif [ "$SKIP_BUILD" != 'yes' ]; then
	echo "[ * ] Web UI assets already built, skipping npm build."
fi

#----------------------------------------------------------#
#                 2. Overlay fork source                    #
#----------------------------------------------------------#
cp -a "$SRC_DIR/bin/." "$HESTIA/bin/"
cp -a "$SRC_DIR/func/." "$HESTIA/func/"
cp -a "$SRC_DIR/install/." "$HESTIA/install/"
cp -a "$SRC_DIR/web/." "$HESTIA/web/"
if [ -d "$SRC_DIR/lib" ]; then
	mkdir -p "$HESTIA/lib"
	cp -a "$SRC_DIR/lib/." "$HESTIA/lib/"
fi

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
	if [ "$DOVECOT_VER" = "2.4" ] && [ -d "$HESTIA/install/common/dovecot/2.4/conf.d" ]; then
		cp -rf "$HESTIA/install/common/dovecot/2.4/conf.d/." "/etc/dovecot/conf.d/" 2> /dev/null || true
	elif [ -d "$HESTIA/install/common/dovecot/2.3/conf.d" ]; then
		cp -rf "$HESTIA/install/common/dovecot/2.3/conf.d/." "/etc/dovecot/conf.d/" 2> /dev/null || true
	fi
	systemctl reload dovecot 2> /dev/null || systemctl restart dovecot 2> /dev/null || true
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
