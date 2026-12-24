#!/bin/bash
# Compiled panel UI (web/js/dist, web/css/*.min.css). Git holds only the sources,
# so an update has to build them; copying an old build over a panel with new
# templates breaks every page.

# True when every compiled file exists and is newer than all of its sources
# ui_assets_current SRC_DIR
ui_assets_current() {
	local dir="$1" out
	for out in web/js/dist/main.min.js web/css/nexvia-modern.min.css web/css/themes/default.min.css web/css/themes/dark.min.css; do
		[ -s "$dir/$out" ] || return 1
		[ -z "$(find "$dir/web/js/src" "$dir/web/css/src" "$dir/build.js" "$dir/package-lock.json" \
			-type f -newer "$dir/$out" -print -quit)" ] || return 1
	done
}

# build_ui_assets SRC_DIR
build_ui_assets() {
	local dir="$1" log rc=0
	command -v npm > /dev/null 2>&1 || {
		echo "[!] npm not found: apt-get install nodejs npm"
		return 1
	}
	log=$(mktemp) || return 1
	(
		cd "$dir" || exit 1
		npm ci --no-audit --no-fund || npm install --no-audit --no-fund || exit 1
		npm run build
	) > "$log" 2>&1 && ui_assets_current "$dir" || rc=1
	[ "$rc" -eq 0 ] || tail -n 5 "$log"
	rm -f "$log"
	return "$rc"
}
