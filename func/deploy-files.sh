#!/bin/bash
# File operations of the GitHub deploy commands inside a customer's docroot.
#
# The customer owns the docroot and can replace any part of it with a link while
# a command runs. Root therefore prepares everything in its own temporary folder;
# whatever reads or writes the docroot runs with the customer's privileges.
# Needs $user and func/main.sh.

# deploy_drop_outside_links CLONE
# Root reads files of the clone (.env, *.sql): remove links that leave it.
deploy_drop_outside_links() {
	local clone_real link
	clone_real=$(realpath "$1")
	while IFS= read -r -d '' link; do
		[[ "$(realpath -m -- "$link")" == "$clone_real/"* ]] && continue
		echo "[!] Skipping a link that points outside the repository: ${link#"$1"/}"
		rm -f -- "${link:?}"
	done < <(find "$1" -type l -print0)
}

# deploy_replace_docroot CLONE DOCROOT
deploy_replace_docroot() {
	# Files an earlier version left behind as root; -h never follows a link
	chown -R -h -P "$user:$user" "$2" 2> /dev/null
	tar -C "$1" -cf - . | user_exec bash -c '
		cd -- "${1:?}" && find . -mindepth 1 -delete && tar --no-same-owner --no-overwrite-dir -xf -
	' bash "$2"
	[ "${PIPESTATUS[*]}" = '0 0' ]
}

# deploy_write_file FILE < content
deploy_write_file() {
	user_exec bash -c 'umask 077; rm -f -- "${1:?}" && cat > "$1"' bash "$1"
}

# deploy_set_env FILE KEY VALUE (FILE is root's own copy)
deploy_set_env() {
	local value
	if grep -q "^$2=" "$1" 2> /dev/null; then
		value=$(printf '%s' "$3" | sed -e 's/[\\|&]/\\&/g')
		sed -i "s|^$2=.*|$2=$value|" "$1"
	else
		# The last line of the file may lack its newline
		[ -s "$1" ] && [ -n "$(tail -c 1 "$1")" ] && echo >> "$1"
		printf '%s=%s\n' "$2" "$3" >> "$1"
	fi
}

# deploy_import_sql DATABASE PASSWORD FILE
# The client runs commands ("\!") and reads files (LOAD DATA LOCAL) named in the
# SQL of the repository, so it must not run as root.
deploy_import_sql() {
	MYSQL_PWD="$2" user_exec mariadb --no-defaults -u "$1" "$1" < "$3" > /dev/null 2>&1
}

# deploy_harden_docroot DOCROOT
deploy_harden_docroot() {
	local secret
	chown -R -h -P "$user:$user" "$1"
	# go-w/go+rX instead of a flat 644: executables (node_modules/.bin) must stay executable.
	user_exec find "$1" \( -name node_modules -o -name .git \) -prune -o ! -type l -exec chmod u+rwX,go+rX,go-w {} + 2> /dev/null
	for secret in "$1"/.env "$1"/.env.bak-*; do
		[ -f "$secret" ] && [ ! -L "$secret" ] && user_exec chmod 600 -- "$secret"
	done
	# deploy.php holds the webhook secret: owner and web server group only
	if [ -f "$1/deploy.php" ] && [ ! -L "$1/deploy.php" ]; then
		chown -h "$user:${WEB_RGROUPS:-www-data}" "$1/deploy.php"
		user_exec chmod 640 -- "$1/deploy.php"
	fi
	[ -d "$1/.git" ] && [ ! -L "$1/.git" ] && user_exec chmod -R 700 -- "$1/.git"
	return 0
}
