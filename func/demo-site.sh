#!/bin/bash
# Nexvia demo sites — shared helpers for bin/v-*-demo-site scripts.
#
# Demo sites publish a git repository under a secret path of the panel
# domain, e.g. https://panel.example.com/onlymutfak-1a2b3c4d5e6f7a8b/
# The random 16-hex suffix makes the URL unguessable; that IS the access
# control (client demos — no accounts, no passwords).
#
# Disk layout:
#   /var/lib/hestia/demos/<slug>/        published tree (served by nginx)
#   /var/lib/hestia/demos/<slug>/.src    git clone (pulled on every update)
#   /var/lib/hestia/demos/.npm           shared npm cache (--build demos)
# Registry (one file per demo, sourceable key='val'):
#   $HESTIA/data/users/<user>/demo-sites/<slug>.conf
# nginx: one location file per demo in /etc/nginx/demo-sites/<slug>.conf,
# included from the panelproxy SSL template.
#
# Two demo kinds:
#   plain  — repo (or SUBDIR of it) is published as-is (static HTML / PHP)
#   build  --build=CMD [--dist=DIR]: CMD runs inside .src before publishing
#            (e.g. "npm ci && npm run build" for Astro/Vite/Next-export);
#            the built DIST folder (default: repo root) is published. Builds
#            run as DEMO_BUILD_USER, NOT the jailed pool user — npm needs
#            registry egress the nftables jail deliberately blocks.

DEMO_DEMOS_DIR="/var/lib/hestia/demos"
DEMO_NGINX_DIR="/etc/nginx/demo-sites"
DEMO_POOL_USER="nexviademo"
DEMO_POOL_GROUP="nexviademo"
# Unprivileged user with normal network access for repo builds (npm/pip/…).
# Created by v-ensure-demo-sites alongside the pool user.
DEMO_BUILD_USER="nexviabuild"
DEMO_BUILD_GROUP="nexviabuild"

# Socket of the demo php-fpm pool: derived from where v-ensure-demo-sites
# actually installed it (highest installed FPM when first created), so
# generated nginx confs stay in sync with the deployed pool.
demo_php_sock() {
	local p v
	for p in /etc/php/*/fpm/pool.d/nexvia-demo.conf; do
		if [ -f "$p" ]; then
			v="${p#/etc/php/}"
			v="${v%%/*}"
			echo "/run/php/php${v}-fpm-nexviademo.sock"
			return
		fi
	done
	echo "/run/php/php8.5-fpm-nexviademo.sock"
}
DEMO_PHP_SOCK=$(demo_php_sock)

# <name>-<16 hex>: name is lowercase letters/digits/dashes.
demo_slug_format_valid() {
	[[ "$1" =~ ^[a-z0-9][a-z0-9-]{0,40}-[a-f0-9]{16}$ ]]
}

# Lowercase, dashes, max 30 chars — safe for URLs and file names.
demo_sanitize_name() {
	printf '%s' "$1" | tr '[:upper:]' '[:lower:]' | sed -E 's/[^a-z0-9]+/-/g; s/^[-]+|[-]+$//g' | cut -c1-30
}

# Run git as the demo's git user (files it creates must be owned by it so
# PHP/build can write inside its own demo tree). Plain demos use the jailed
# pool user; --build demos use the build user (it owns .src after the first
# build). Set DEMO_GIT_USER before calling to override. The GitHub token
# is fed via GIT_ASKPASS, never in the URL or on the command line.
demo_git() {
	local run_user="${DEMO_GIT_USER:-$DEMO_POOL_USER}"
	local run_group="$DEMO_POOL_GROUP"
	[ "$run_user" = "$DEMO_BUILD_USER" ] && run_group="$DEMO_BUILD_GROUP"
	local use_token=0 a askpass="" rc dir_next=0 repo_dir=""
	for a in "$@"; do
		[[ "$a" =~ ^https://github\.com/ ]] && use_token=1
		# On fetch/reset the remote URL is NOT an argument — it lives in the
		# repo's .git/config. Probe the -C <dir> repo for a github remote,
		# otherwise private-repo fetches run without credentials and 401.
		if [ "$dir_next" = "1" ]; then
			repo_dir="$a"
			dir_next=0
		elif [ "$a" = "-C" ]; then
			dir_next=1
		fi
	done
	if [ "$use_token" = "0" ] && [ -n "$repo_dir" ] \
		&& grep -q 'https://github\.com/' "$repo_dir/.git/config" 2>/dev/null; then
		use_token=1
	fi
	if [ "$use_token" = "1" ] && [ -n "$GITHUB_TOKEN" ]; then
		askpass=$(mktemp /tmp/nexvia-demo-askpass.XXXXXX)
		printf '#!/bin/sh\nprintf "%%s\\n" "$NEXVIA_GIT_TOKEN"\n' > "$askpass"
		chmod 700 "$askpass"
		chown "$run_user:$run_group" "$askpass"
		runuser -u "$run_user" -- env HOME="$DEMO_DEMOS_DIR" \
			NEXVIA_GIT_TOKEN="$GITHUB_TOKEN" GIT_ASKPASS="$askpass" \
			GIT_TERMINAL_PROMPT=0 git -c credential.helper= "$@"
		rc=$?
		rm -f "$askpass"
	else
		runuser -u "$run_user" -- env HOME="$DEMO_DEMOS_DIR" \
			GIT_TERMINAL_PROMPT=0 git -c credential.helper= "$@"
		rc=$?
	fi
	return $rc
}

# Turn git clone stderr (file $1) into a one-line, token-free reason for
# the panel. $2 is owner/repo, used in the hints.
demo_clone_error_reason() {
	local errfile="$1" repo="$2" raw last hint=""
	raw=$(sed -E 's/(github_pat_|gh[pousr]_)[A-Za-z0-9_]+/***/g; s#https://[^@/ ]+@#https://#g' \
		"$errfile" 2>/dev/null | tr -d '\r')
	last=$(grep -E '^(fatal|error):' <<<"$raw" | tail -n 1 | cut -c1-200)
	[ -n "$last" ] || last=$(grep -v '^\s*$' <<<"$raw" | grep -v '^Cloning into' | tail -n 1 | cut -c1-200)
	if [ -z "$GITHUB_TOKEN" ] && grep -qiE 'not found|could not read Username|Authentication failed|terminal prompts disabled' <<<"$raw"; then
		hint="no GITHUB_TOKEN is configured and ${repo} is private or does not exist — set one in Server > GitHub"
	elif grep -qiE 'Repository not found|could not read Username|terminal prompts disabled|returned error: 404' <<<"$raw"; then
		hint="repository not found or the GitHub token cannot access it — add ${repo} to the token's repository access (fine-grained PAT: Repository access + Contents: Read) or check the name"
	elif grep -qiE 'Authentication failed|Invalid username or (password|token)|returned error: 401' <<<"$raw"; then
		hint="GitHub rejected the token (expired or revoked) — create a new token and save it in Server > GitHub"
	elif grep -qiE 'returned error: 403|SAML|SSO' <<<"$raw"; then
		hint="access denied (403) — the organization may require approving or SSO-authorizing the token for ${repo}"
	elif grep -qiE 'No space left' <<<"$raw"; then
		hint="no space left on the server disk"
	elif demo_clone_is_network_error "$errfile"; then
		hint="network error talking to github.com (retried 3 times)"
	fi
	if [ -n "$hint" ]; then
		[ -n "$last" ] && hint="${hint} [git: ${last}]"
		echo "$hint"
	else
		echo "${last:-unknown git error}"
	fi
}

# True when git clone stderr (file $1) looks like a transient network error.
demo_clone_is_network_error() {
	grep -qiE 'Could not resolve host|Failed to connect|timed out|Connection refused|Connection reset|RPC failed|early EOF|unexpected disconnect|HTTP/2 stream|SSL_ERROR|GnuTLS|returned error: 5[0-9][0-9]' "$1" 2>/dev/null
}

# Publish the clone (.src[/subdir]) into the served tree, then normalize
# permissions: dirs 755 / files 644 owned by the pool user (nginx reads
# statics, PHP may write inside its own tree). .src is locked to 700 so
# nginx can never traverse into the git clone. node_modules is never
# published (build demos carry it inside .src; the served tree gets only
# the built output).
demo_publish_tree() {
	local slug="$1" subdir="$2"
	local src="$DEMO_DEMOS_DIR/$slug/.src"
	[ -n "$subdir" ] && src="$src/$subdir"
	[ -d "$src" ] || return 1
	rsync -a --delete \
		--exclude='.git*' --exclude='.src' --exclude='node_modules' \
		"$src"/ "$DEMO_DEMOS_DIR/$slug"/ || return 1
	demo_fix_perms "$slug"
}

demo_fix_perms() {
	local slug="$1" base="$DEMO_DEMOS_DIR/$slug"
	# Published tree only — .src is pruned: its ownership depends on the
	# demo kind (pool user for plain demos, build user for --build demos)
	# and must survive republishes, since git fetch on update runs as that
	# user. It stays mode 700 so nginx can never traverse into the clone.
	( cd "$base" && find . -name .src -prune -o -print0 | xargs -0 -r chown "$DEMO_POOL_USER:$DEMO_POOL_GROUP" )
	( cd "$base" && find . -name .src -prune -o -type d -exec chmod 755 {} + )
	( cd "$base" && find . -name .src -prune -o -type f -exec chmod 644 {} + )
	chmod 700 "$base/.src" 2>/dev/null || true
	chmod 755 "$base"
}

# Run a repo build command (e.g. "npm ci && npm run build") inside .src as
# the unjailed build user. The pool user's nftables jail blocks the npm
# registry, so builds must not run as it. NEXVIA_DEMO_BASE carries the
# demo's URL base path ('/<slug>/') so frameworks can bake it in (Astro
# --base, Vite base, Next basePath) — root-absolute links would otherwise
# escape the demo location and 404 against the panel root.
demo_build_run() {
	# $1 slug, $2 build_cmd
	local dir="$DEMO_DEMOS_DIR/$1"
	[ -d "$dir/.src" ] || return 1
	id "$DEMO_BUILD_USER" >/dev/null 2>&1 || {
		echo " [!] build user $DEMO_BUILD_USER missing — run: v-ensure-demo-sites" >&2
		return 1
	}
	chown -R "$DEMO_BUILD_USER:$DEMO_BUILD_GROUP" "$dir/.src"
	install -d -m 700 -o "$DEMO_BUILD_USER" -g "$DEMO_BUILD_GROUP" \
		"$DEMO_DEMOS_DIR/.npm" "$DEMO_DEMOS_DIR/.cache" "$DEMO_DEMOS_DIR/.config" 2>/dev/null || true
	runuser -u "$DEMO_BUILD_USER" -- \
		env HOME="$DEMO_DEMOS_DIR" \
		PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin" \
		NEXVIA_DEMO="1" NEXVIA_DEMO_BASE="/$1/" \
		XDG_CACHE_HOME="$DEMO_DEMOS_DIR/.cache" \
		XDG_CONFIG_HOME="$DEMO_DEMOS_DIR/.config" \
		ASTRO_TELEMETRY_DISABLED="1" NPM_CONFIG_TELEMETRY="false" \
		npm_config_cache="$DEMO_DEMOS_DIR/.npm" \
		bash -c "cd '$dir/.src' && $2"
}

# One nginx location file per demo. `root` (not alias!) so the URI path
# /<slug>/... maps straight onto $DEMO_DEMOS_DIR/<slug>/... and the nested
# php regex stays correct. try_files falls back to the site's own
# index.php so front-controller PHP apps work out of the box.
#
# $5 (optional): extra fastcgi_param lines — per-demo environment for
# DB-backed apps (fastcgi params are NOT inherited into the php location
# once it declares its own, so they must be injected inside it).
demo_gen_nginx_conf() {
	local slug="$1" owner="$2" repo="$3" branch="$4" env_params="${5:-}"
	cat > "$DEMO_NGINX_DIR/$slug.conf" <<NXV_DEMO_EOF
# Nexvia demo site: $slug (owner: $owner) — $repo @$branch
# Managed by v-add-demo-site / v-delete-demo-site — DO NOT EDIT.
location = /$slug {
	return 301 /$slug/;
}
location ^~ /$slug/ {
	root $DEMO_DEMOS_DIR;
	index index.php index.html index.htm;

	add_header X-Robots-Tag "noindex, nofollow, noarchive" always;
	add_header Cache-Control "no-cache, must-revalidate" always;

	access_log /var/log/nginx/demos.access.log main;
	error_log  /var/log/nginx/demos.error.log error;

	try_files \$uri \$uri/ \$uri.html /$slug/index.php;

	# dotfiles: .git, .env, .src …
	location ~ /\. {
		deny all;
		return 404;
	}
	# sensitive file types
	location ~* \.(sql|bak|old|orig|save|swp|log|ini|env|sqlite|db|sh|md|lock|yml|yaml|toml|conf)$ {
		deny all;
		return 404;
	}

	location ~ [^/]\.php(/|\$) {
		# Mevcut PHP dosyası yoksa demo kökündeki index.php'ye (front
		# controller) düş — public/ altında yaşayan uygulamaların
		# /admin/login.php gibi doğrudan .php URL'leri böylece çalışır.
		try_files \$fastcgi_script_name /$slug/index.php\$is_args\$args;
		include /etc/nginx/fastcgi_params;
		fastcgi_pass unix:$DEMO_PHP_SOCK;
		fastcgi_index index.php;
		fastcgi_param SCRIPT_FILENAME \$request_filename;
		# Per-slug jail: overrides the pool-wide open_basedir (request-time
		# admin value wins over pool default) so one demo can never read
		# another demo's tree.
		fastcgi_param PHP_ADMIN_VALUE "open_basedir=$DEMO_DEMOS_DIR/$slug:/var/lib/php/sessions:/tmp:/usr/share/php";
$env_params
		fastcgi_read_timeout 60s;
	}
}
NXV_DEMO_EOF
	# The conf may carry per-demo DB credentials — keep it root-only.
	chmod 640 "$DEMO_NGINX_DIR/$slug.conf"
}

# Validate config, then graceful reload (never a hard restart — the panel
# itself is proxied through this nginx instance; restart = CF 521).
demo_nginx_apply() {
	nginx -t >/dev/null 2>&1 || return 1
	systemctl reload nginx || return 1
}

demo_reg_file() {
	echo "$HESTIA/data/users/$1/demo-sites/$2.conf"
}

# Purge the panel domain's caches (nginx/OPcache/Cloudflare) after a demo
# changed, mirroring v-update-web-domain-git's deploy flow. The panel
# domain is discovered from the live conf that includes demo-sites.
demo_purge_cache() {
	local conf domain owner uc
	for conf in /etc/nginx/conf.d/domains/*.ssl.conf; do
		[ -f "$conf" ] || continue
		grep -q "demo-sites" "$conf" || continue
		domain=$(basename "$conf" .ssl.conf)
		for uc in "$HESTIA"/data/users/*/web.conf; do
			if grep -q "^DOMAIN='$domain' " "$uc" 2>/dev/null; then
				# /usr/local/hestia/data/users/<user>/web.conf -> <user>
				owner=$(basename "$(dirname "$uc")")
				break
			fi
		done
		break
	done
	if [ -z "$owner" ] || [ -z "$domain" ] || [ ! -x "$BIN/v-purge-web-domain-cache" ]; then
		return 0
	fi
	$BIN/v-purge-web-domain-cache "$owner" "$domain" all >/dev/null 2>&1 \
		&& echo "[*] Panel domain cache purged ($domain)." \
		|| echo "[!] Panel domain cache purge reported an error ($domain)."
}

# Read one key='val' pair from a registry file without sourcing it
# (sourcing would clobber the caller's shell variables).
demo_reg_key() {
	sed -n "s/^$2='\(.*\)'$/\1/p" "$1" | head -1
}

demo_reg_set_key() {
	sed -i "s|^$2='.*'|$2='$3'|" "$1"
}

# ---------------------------------------------------------------------
# MySQL-backed demos (admin panels, DB-requiring PHP apps)
# ---------------------------------------------------------------------
# A demo can request its own MariaDB database + user, created with the
# demo and dropped with it. Credentials reach the app two ways:
#   * per-request FastCGI params (getenv()/$_SERVER in PHP):
#       DB_HOST, DB_NAME, DB_USER, DB_PASS
#       (+ <PREFIX>_DB_HOST/… copies when --db=PREFIX was given)
#   * the install hook's environment (demo_install_run).
# mysql runs as root over the unix socket (MariaDB socket auth). The
# database and user are named after the slug's 16-hex suffix, so they are
# unique per demo and regenerated on re-create.

demo_db_host() {
	# 'localhost' (not 127.0.0.1!): the demo PHP jail (nxv_phpjail nftables)
	# blocks ALL TCP egress for the pool user, but cannot filter unix
	# sockets — and PHP's mysqlnd routes host=localhost through
	# /run/mysqld/mysqld.sock. DB users are provisioned at 'localhost'
	# (and 127.0.0.1 for good measure) accordingly.
	echo "${DEMO_DB_HOST:-localhost}"
}

demo_db_provision() {
	# $1 = slug → drops & (re)creates db+user, echoes "db user pass"
	local hex dbn dbu pass
	hex="${1##*-}"
	[[ "$hex" =~ ^[a-f0-9]{16}$ ]] || return 1
	dbn="demo_${hex}"
	dbu="d${hex}"
	pass=$(openssl rand -hex 16) || return 1
	mysql <<SQL || return 1
DROP DATABASE IF EXISTS \`$dbn\`;
DROP USER IF EXISTS \`$dbu\`@'localhost';
DROP USER IF EXISTS \`$dbu\`@'127.0.0.1';
CREATE DATABASE \`$dbn\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER \`$dbu\`@'localhost' IDENTIFIED BY '$pass';
CREATE USER \`$dbu\`@'127.0.0.1' IDENTIFIED BY '$pass';
GRANT ALL PRIVILEGES ON \`$dbn\`.* TO \`$dbu\`@'localhost';
GRANT ALL PRIVILEGES ON \`$dbn\`.* TO \`$dbu\`@'127.0.0.1';
SQL
	echo "$dbn $dbu $pass"
}

demo_db_drop() {
	# $1 = slug — idempotent, never fails the caller
	local hex dbn dbu
	hex="${1##*-}"
	[[ "$hex" =~ ^[a-f0-9]{16}$ ]] || return 0
	dbn="demo_${hex}"
	dbu="d${hex}"
	mysql <<SQL 2>/dev/null
DROP DATABASE IF EXISTS \`$dbn\`;
DROP USER IF EXISTS \`$dbu\`@'localhost';
DROP USER IF EXISTS \`$dbu\`@'127.0.0.1';
SQL
	return 0
}

demo_db_fastcgi_params() {
	# $1 db, $2 user, $3 pass, $4 prefix (optional, e.g. URBANA)
	# → fastcgi_param lines injected into the demo's php location.
	local db="$1" usr="$2" pass="$3" pfx="${4:-}" host
	host=$(demo_db_host)
	printf '\t\tfastcgi_param DB_HOST "%s";\n' "$host"
	printf '\t\tfastcgi_param DB_NAME "%s";\n' "$db"
	printf '\t\tfastcgi_param DB_USER "%s";\n' "$usr"
	printf '\t\tfastcgi_param DB_PASS "%s";\n' "$pass"
	if [ -n "$pfx" ]; then
		printf '\t\tfastcgi_param %s_DB_HOST "%s";\n' "$pfx" "$host"
		printf '\t\tfastcgi_param %s_DB_NAME "%s";\n' "$pfx" "$db"
		printf '\t\tfastcgi_param %s_DB_USER "%s";\n' "$pfx" "$usr"
		printf '\t\tfastcgi_param %s_DB_PASS "%s";\n' "$pfx" "$pass"
	fi
	printf '\t\tfastcgi_param NEXVIA_DEMO "1";\n'
}

demo_install_run() {
	# $1 slug, $2 install_cmd, $3 db, $4 dbuser, $5 dbpass, $6 run_user (opt)
	# Runs the command as the demo pool user inside the demo's .src clone
	# (repo code — same trust level as the demo's PHP itself) with the
	# demo's DB credentials in the environment. db args may be empty.
	# --build demos pass the build user instead: their .src is 700
	# build-owned, the pool user cannot enter it.
	local dir="$DEMO_DEMOS_DIR/$1/.src"
	local run_user="${6:-$DEMO_POOL_USER}"
	[ -d "$dir" ] || return 1
	runuser -u "$run_user" -- env HOME="$DEMO_DEMOS_DIR" \
		PATH="/usr/local/bin:/usr/bin:/bin" NEXVIA_DEMO=1 \
		DB_HOST="$(demo_db_host)" DB_NAME="$3" DB_USER="$4" DB_PASS="$5" \
		bash -c "cd '$dir' && $2"
}

# Auto-detect the repo's PHP installer so --install does not have to be
# typed for the common layouts (bin/install.php, install.php, …).
# Echoes "php <path relative to the repo root>" or nothing (rc 1).
# Order: curated conventional paths (subdir variants first when SUBDIR is
# set), then a shallow fuzzy pass (depth <= 3, install*/setup*.php) with
# .git/node_modules/vendor pruned and uninstall-ish names skipped.
demo_install_detect() {
	# $1 repo root (.src), $2 subdir (optional, relative to $1)
	local root="$1" sub="${2:-}" f
	[ -d "$root" ] || return 1
	local names=(
		"bin/install.php" "install.php" "installer.php" "setup.php"
		"install/index.php" "installer/index.php" "scripts/install.php"
		"public/install.php"
	)
	local candidates=()
	if [ -n "$sub" ]; then
		for f in "${names[@]}"; do candidates+=("$sub/$f"); done
	fi
	candidates+=("${names[@]}")
	for f in "${candidates[@]}"; do
		if [ -f "$root/$f" ]; then
			echo "php $f"
			return 0
		fi
	done
	while IFS= read -r f; do
		case "${f##*/}" in
			uninstall*|*uninstall*|reinstall*)
				continue
				;;
		esac
		echo "php $f"
		return 0
	done < <(cd "$root" 2>/dev/null && find . -maxdepth 3 \
		\( -name .git -o -name node_modules -o -name vendor \) -prune -o \
		-type f \( -iname 'install*.php' -o -iname 'setup*.php' \) \
		-print 2>/dev/null | sed 's|^\./||' | LC_ALL=C sort)
	return 1
}

# ---------------------------------------------------------------------
# Runtime Docker demos (--engine=docker: Next.js SSR, .NET, Node, Compose)
# ---------------------------------------------------------------------

# Allocate an unused loopback port in 10100-10999 (dedicated demo range).
demo_docker_alloc_port() {
	local p used_ports
	used_ports=$(ss -tlnH 2>/dev/null | awk '{print $4}' | sed -E 's/.*:([0-9]+)$/\1/' | sort -u)
	for p in $(seq 10100 10999); do
		if ! printf '%s\n' "$used_ports" | grep -qx "$p" \
			&& ! grep -rq "DOCKER_PORT='$p'" "$HESTIA"/data/users/*/demo-sites/*.conf 2>/dev/null; then
			echo "$p"
			return 0
		fi
	done
	return 1
}

# Detect container listen port from explicit override, Dockerfile EXPOSE, or stack hints.
demo_docker_detect_port() {
	local src="$1" explicit="${2:-}" exp
	if [ -n "$explicit" ]; then
		echo "$explicit"
		return 0
	fi
	if [ -f "$src/Dockerfile" ]; then
		exp=$(grep -iE '^[[:space:]]*EXPOSE[[:space:]]+[0-9]+' "$src/Dockerfile" | head -1 | awk '{print $2}' | sed 's|/.*||')
		if [[ "$exp" =~ ^[0-9]+$ ]]; then
			echo "$exp"
			return 0
		fi
	fi
	if ls "$src"/*.csproj >/dev/null 2>&1 || ls "$src"/*.sln >/dev/null 2>&1; then
		echo "8080"
		return 0
	fi
	echo "3000"
}

# Reject dangerous Docker directives in demo repos (privileged, host net/pid, docker.sock).
demo_docker_preflight() {
	local src="$1" f
	for f in "$src/docker-compose.yml" "$src/docker-compose.yaml" "$src/compose.yml" "$src/compose.yaml"; do
		[ -f "$f" ] || continue
		if grep -qiE 'privileged:[[:space:]]*true|/var/run/docker\.sock|network_mode:[[:space:]]*["'\'']?host|pid:[[:space:]]*["'\'']?host' "$f"; then
			echo " [!] Security preflight rejected unsafe compose directive in $(basename "$f")" >&2
			return 1
		fi
	done
	return 0
}

# Build and start a hardened runtime container for the demo bound strictly to 127.0.0.1:<host_port>.
demo_docker_up() {
	# $1 slug, $2 host_port, $3 container_port
	local slug="$1" host_port="$2" cport="$3"
	local src="$DEMO_DEMOS_DIR/$slug/.src"
	local cname="nexvia-demo-${slug}"
	local img="nexvia-demo-${slug}:latest"
	local df="$src/Dockerfile"

	command -v docker >/dev/null 2>&1 || { echo " [!] docker not installed" >&2; return 1; }
	[ -d "$src" ] || return 1
	demo_docker_preflight "$src" || return 1

	# Auto-generate an ephemeral Dockerfile if the repo ships Node/Next or .NET without one
	if [ ! -f "$df" ]; then
		if [ -f "$src/package.json" ]; then
			df="$src/.nexvia-demo.Dockerfile"
			cat > "$df" <<DOCKER_NODE_EOF
FROM node:22-alpine
WORKDIR /app
COPY package*.json ./
RUN if [ -f package-lock.json ]; then npm ci; else npm install; fi
COPY . .
ARG NEXVIA_DEMO_BASE="/"
ENV NEXVIA_DEMO=1
ENV NEXVIA_DEMO_BASE=\${NEXVIA_DEMO_BASE}
ENV NODE_ENV=production
RUN npm run build || true
ENV PORT=${cport}
EXPOSE ${cport}
CMD ["npm", "start"]
DOCKER_NODE_EOF
		elif ls "$src"/*.csproj >/dev/null 2>&1 || ls "$src"/*.sln >/dev/null 2>&1; then
			df="$src/.nexvia-demo.Dockerfile"
			cat > "$df" <<DOCKER_NET_EOF
FROM mcr.microsoft.com/dotnet/sdk:9.0 AS build
WORKDIR /src
COPY . .
RUN dotnet publish -c Release -o /app/publish
FROM mcr.microsoft.com/dotnet/aspnet:9.0
WORKDIR /app
COPY --from=build /app/publish .
ENV ASPNETCORE_URLS=http://+:${cport}
EXPOSE ${cport}
ENTRYPOINT ["sh", "-c", "dll=\$(ls *.dll | grep -vE '^(Microsoft|System)\\.' | head -1); exec dotnet \"\$dll\""]
DOCKER_NET_EOF
		else
			echo " [!] --engine=docker requires a Dockerfile, package.json, or *.csproj at repo root" >&2
			return 1
		fi
	fi

	nice -n 19 ionice -c3 docker build \
		-f "$df" \
		--build-arg "NEXVIA_DEMO_BASE=/${slug}/" \
		--build-arg "BASE_PATH=/${slug}/" \
		-t "$img" "$src" || return 1

	docker rm -f "$cname" >/dev/null 2>&1 || true
	docker run -d \
		--name "$cname" \
		--restart unless-stopped \
		--memory 512m \
		--cpus 1 \
		--security-opt no-new-privileges:true \
		-e "NEXVIA_DEMO=1" \
		-e "NEXVIA_DEMO_BASE=/${slug}/" \
		-e "PORT=${cport}" \
		-e "ASPNETCORE_URLS=http://+:${cport}" \
		-p "127.0.0.1:${host_port}:${cport}" \
		"$img" >/dev/null || return 1
}

demo_docker_down() {
	local slug="$1"
	local cname="nexvia-demo-${slug}"
	local img="nexvia-demo-${slug}:latest"
	command -v docker >/dev/null 2>&1 || return 0
	docker rm -f "$cname" >/dev/null 2>&1 || true
	docker rmi -f "$img" >/dev/null 2>&1 || true
}

demo_gen_docker_nginx_conf() {
	local slug="$1" owner="$2" repo="$3" branch="$4" host_port="$5"
	cat > "$DEMO_NGINX_DIR/$slug.conf" <<NXV_DEMO_DOCKER_EOF
# Nexvia Docker runtime demo site: $slug (owner: $owner) — $repo @$branch
# Managed by v-add-demo-site --engine=docker / v-delete-demo-site — DO NOT EDIT.
location = /$slug {
	return 301 /$slug/;
}
location ^~ /$slug/ {
	add_header X-Robots-Tag "noindex, nofollow, noarchive" always;
	access_log /var/log/nginx/demos.access.log main;
	error_log  /var/log/nginx/demos.error.log error;

	proxy_pass http://127.0.0.1:${host_port}/;
	proxy_http_version 1.1;
	proxy_set_header Upgrade \$http_upgrade;
	proxy_set_header Connection "upgrade";
	proxy_set_header Host \$host;
	proxy_set_header X-Real-IP \$remote_addr;
	proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
	proxy_set_header X-Forwarded-Proto \$scheme;
	proxy_set_header X-Forwarded-Prefix /$slug;
	proxy_read_timeout 90s;
}
NXV_DEMO_DOCKER_EOF
	chmod 640 "$DEMO_NGINX_DIR/$slug.conf"
}
