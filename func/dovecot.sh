#!/bin/bash
# Update of the Dovecot settings shipped with the panel.
# Used by install/nexvia-apply-source.sh and v-update-sys-nexvia.

# sync_dovecot_conf SOURCE_DIR [TARGET_DIR]
# Copies the settings only when they differ, and keeps them only when Dovecot
# accepts the result: otherwise nobody could read mail after its next restart.
sync_dovecot_conf() {
	local src="$1" dst="${2:-/etc/dovecot/conf.d}" old file error
	[ -d "$src" ] && [ -d "$dst" ] || return 0

	local changed=()
	while IFS= read -r -d '' file; do
		cmp -s "$src/$file" "$dst/$file" || changed+=("${file#./}")
	done < <(cd "$src" && find . -type f -print0)
	[ "${#changed[@]}" -gt 0 ] || return 0

	if ! error=$(doveconf -n 2>&1 > /dev/null); then
		echo "[!] dovecot: the current configuration has an error, settings not updated: $(tail -n1 <<< "$error")"
		return 1
	fi
	old=$(mktemp -d) || return 1
	if ! cp -a "$dst/." "$old/"; then
		rm -rf -- "${old:?}"
		return 1
	fi
	for file in "${changed[@]}"; do
		mkdir -p "$(dirname "$dst/$file")"
		cp -f "$src/$file" "$dst/$file"
	done
	if ! error=$(doveconf -n 2>&1 > /dev/null); then
		for file in "${changed[@]}"; do
			if [ -e "$old/$file" ]; then
				cp -af "$old/$file" "$dst/$file"
			else
				rm -f -- "${dst:?}/${file:?}"
			fi
		done
		rm -rf -- "${old:?}"
		echo "[!] dovecot: new settings were rejected, previous ones restored: $(tail -n1 <<< "$error")"
		return 1
	fi
	rm -rf -- "${old:?}"
	systemctl reload dovecot 2> /dev/null || systemctl restart dovecot
}
