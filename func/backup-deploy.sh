#!/bin/bash
# Customer deployments in backups: settings, git token, app service and Docker
# data volumes live outside the home directory (see lib/nexvia_deploy.py).
#
# Layout in the archive, next to the domain's web.conf:
#   deploy/       deploy.conf token status.json releases.json docroot docker-id
#   volumes/      base, <volume>.tar.gz
#   app-start     start command of an app added with v-add-web-domain-app

# Web config keys that are written fresh by the restore itself.
BACKUP_WEB_SKIP_KEYS='U_DISK|U_BANDWIDTH|SUSPENDED|TIME|DATE'

# backup_web_deploy_excludes USER DOMAIN
# tar patterns, one per line: old releases and package caches can be rebuilt.
backup_web_deploy_excludes() {
	local state="$HESTIA/data/users/$1/deploy/$2" live release
	[ -s "$state/status.json" ] || return 0
	live=$(jq -r '.live_release // empty' "$state/status.json" 2> /dev/null)
	for release in $(jq -r 'keys[]' "$state/releases.json" 2> /dev/null); do
		[[ "$release" =~ ^[0-9]{14}$ ]] && [ "$release" != "$live" ] && echo "./app/releases/$release"
	done
	# A release that is being built right now has no entry yet.
	release=$(jq -r 'select(.state == "building") | .release // empty' "$state/status.json" 2> /dev/null)
	[[ "$release" =~ ^[0-9]{14}$ ]] && [ "$release" != "$live" ] && echo "./app/releases/$release"
	printf '%s\n' ./app/home/.npm ./app/home/.cache ./app/home/.nuget ./app/home/.yarn \
		./app/home/.bun ./app/home/.local/share/pnpm ./app/home/.local/share/NuGet
}

# backup_web_deploy USER DOMAIN DEST_DIR
backup_web_deploy() {
	local user=$1 domain=$2 dest=$3 state id file unit
	state="$HESTIA/data/users/$user/deploy/$domain"
	unit="/etc/systemd/system/hestia-app-$user-$domain.service"

	if [ ! -s "$state/deploy.conf" ] && [ -f "$unit" ]; then
		sed -n 's/^ExecStart=//p' "$unit" | head -1 > "$dest/app-start"
	fi
	[ -d "$state" ] || return 0

	mkdir -p "$dest/deploy"
	chmod 700 "$dest/deploy"
	for file in deploy.conf token status.json releases.json docroot; do
		[ -f "$state/$file" ] && cp -p "$state/$file" "$dest/deploy/"
	done

	[ -s "$state/docker/id" ] || return 0
	id=$(cat "$state/docker/id")
	cp "$state/docker/id" "$dest/deploy/docker-id"
	backup_docker_volumes "$id" "nexvia.customer=$id" "$dest/volumes"
}

# backup_docker_volumes PROJECT CONTAINER_LABEL DEST_DIR
backup_docker_volumes() {
	local project=${1:?} label=${2:?} dest=${3:?} volume path rc=0
	local containers=()
	docker info > /dev/null 2>&1 || {
		echo "Docker is not running, the volumes of $project are missing in this backup" >&2
		return 1
	}
	[ -n "$(docker volume ls -q --filter "label=com.docker.compose.project=$project")" ] || return 0
	mkdir -p "$dest"
	# Files of a userns-remapped daemon belong to shifted ids.
	docker info -f '{{.DockerRootDir}}' | sed -n 's|.*/\([0-9]*\)\.[0-9]*$|\1|p' > "$dest/base"
	# Paused containers write nothing: databases see a clean point in time.
	mapfile -t containers < <(docker ps -q --filter "label=$label" --filter status=running)
	[ "${#containers[@]}" -eq 0 ] || docker pause "${containers[@]}" > /dev/null || rc=1
	for volume in $(docker volume ls -q --filter "label=com.docker.compose.project=$project"); do
		path=$(docker volume inspect -f '{{.Mountpoint}}' "$volume")
		(
			set -o pipefail
			tar --numeric-owner -C "${path:?}" -cpf - . | gzip -1 > "$dest/${volume#"${project}_"}.tar.gz"
		) || rc=1
	done
	[ "${#containers[@]}" -eq 0 ] || docker unpause "${containers[@]}" > /dev/null || rc=1
	return "$rc"
}

# restore_web_keys ROW NEW_ROW
# Print NEW_ROW plus every key that only the backed up ROW has. Restoring used
# to drop them: webhook secret, WAF, resource limits, expiry date, HTTP auth ...
restore_web_keys() {
	local pair key value
	local rest=$1 row=$2 extra=''
	while [[ "$rest" =~ ^[[:space:]]*([A-Z][A-Z0-9_]*)=\'([^\']*)\'(.*)$ ]]; do
		key=${BASH_REMATCH[1]}
		value=${BASH_REMATCH[2]}
		rest=${BASH_REMATCH[3]}
		pair="$key='$value'"
		[[ "$key" =~ ^($BACKUP_WEB_SKIP_KEYS)$ ]] && continue
		[[ " $row" == *" $key='"* ]] && continue
		if [ "$key" = 'APP_BACKEND_PORT' ] && [ -n "$value" ]; then
			# Another domain may have got the port in the meantime.
			grep -qs "APP_BACKEND_PORT='$value'" "$HESTIA"/data/users/*/web.conf && continue
			ss -Hltn | grep -qE ":$value\s" && continue
		fi
		extra="$extra $pair"
	done
	# TIME and DATE stay last: other scripts insert keys in front of TIME.
	echo "${row%% TIME=*}$extra TIME=${row#* TIME=}"
}

# restore_web_deploy USER DOMAIN SRC_DIR
# Settings and volumes. The app itself is started later by restore_web_app,
# when the databases are back.
restore_web_deploy() {
	local user=$1 domain=$2 src=$3 state file id
	state="$HESTIA/data/users/${user:?}/deploy/${domain:?}"
	[ -d "$src/deploy" ] || return 0
	mkdir -p "$state"
	chmod 700 "${state%/*}" "$state"
	for file in deploy.conf token status.json releases.json docroot; do
		rm -f "${state:?}/${file:?}"
		[ -f "$src/deploy/$file" ] && install -m 600 -o root -g root "$src/deploy/$file" "$state/$file"
	done
	[ -s "$src/deploy/docker-id" ] || return 0

	id=$(cat "$src/deploy/docker-id")
	if [ -s "$state/docker/id" ]; then
		id=$(cat "$state/docker/id")
	else
		[[ "$id" =~ ^nxc-[0-9a-f]{16}$ ]] || return 1
		# The id names volumes: it must never be the one of another customer.
		if grep -qsxF "$id" "$HESTIA"/data/users/*/deploy/*/docker/id; then
			id="nxc-$(openssl rand -hex 8)"
		fi
		mkdir -p "$state/docker"
		chmod 700 "$state/docker"
		echo "$id" > "$state/docker/id"
	fi
	# Built images are not in the backup: the release is built again.
	rm -rf "${state:?}"/docker/compose-*.json "${state:?}"/docker/src-* "${state:?}/docker/current"
	restore_web_volumes "$id" "$src/volumes"
}

# restore_web_volumes ID SRC_DIR
restore_web_volumes() {
	local id=${1:?} src=$2 file name path base now rc=0
	compgen -G "$src/*.tar.gz" > /dev/null || return 0
	docker info > /dev/null 2>&1 || {
		echo "Docker is not running, volumes were not restored" >&2
		return 1
	}
	docker ps -aq --filter "label=nexvia.customer=$id" | xargs -r docker rm -f > /dev/null
	base=$(cat "$src/base" 2> /dev/null)
	now=$(docker info -f '{{.DockerRootDir}}' | sed -n 's|.*/\([0-9]*\)\.[0-9]*$|\1|p')
	for file in "$src"/*.tar.gz; do
		name=$(basename "$file" .tar.gz)
		[[ "$name" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]*$ ]] || continue
		docker volume create --label "com.docker.compose.project=$id" --label "com.docker.compose.volume=$name" \
			"${id}_$name" > /dev/null || {
			rc=1
			continue
		}
		path=$(docker volume inspect -f '{{.Mountpoint}}' "${id}_$name")
		# Only ever empty this customer's own volume directory.
		if [[ "$path" != */volumes/"${id}_$name"/_data ]] || [ ! -d "$path" ]; then
			rc=1
			continue
		fi
		find "${path:?}" -mindepth 1 -delete
		tar --numeric-owner -C "$path" -xpzf "$file" || rc=1
		if [ "${base:-0}" != "${now:-0}" ]; then
			python3 -I "$HESTIA/lib/nexvia-shift-owner.py" "$path" "$((${now:-0} - ${base:-0}))" || rc=1
		fi
	done
	return "$rc"
}

# restore_web_app USER DOMAIN [APP_START_FILE]
restore_web_app() {
	local user=$1 domain=$2 start=$3 type
	if [ -s "$HESTIA/data/users/$user/deploy/$domain/deploy.conf" ]; then
		python3 -I "$HESTIA/lib/nexvia_deploy.py" restore "$user" "$domain"
	elif [ -s "$start" ]; then
		type=$(grep -F "DOMAIN='$domain'" "$HESTIA/data/users/$user/web.conf" | sed -n "s/.* APP_TYPE='\([a-z]*\)'.*/\1/p")
		[ -z "$type" ] || "$BIN/v-add-web-domain-app" "$user" "$domain" "$type" "$(cat "$start")"
	fi
}
