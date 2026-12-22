#!/bin/bash

#===========================================================================#
#                                                                           #
# NexviaCP - Automatic SSL Queue Function Library                           #
#                                                                           #
#===========================================================================#

# One line per domain: USER|DOMAIN|ADDED|ATTEMPTS|NEXT (NEXT: epoch of the next
# try). Written only under AUTO_SSL_LOCK, so that domains added while
# v-process-auto-le-queue is waiting for Let's Encrypt are not lost.

AUTO_SSL_QUEUE="$HESTIA/data/queue/auto-le.queue"
AUTO_SSL_LOCK="/run/lock/nexvia-auto-le-queue.lock"

# auto_ssl_set USER DOMAIN [ADDED ATTEMPTS NEXT]: replace the entry, or drop it.
auto_ssl_set() {
	(
		umask 027
		flock 8
		mkdir -p "$HESTIA/data/queue"
		touch "$AUTO_SSL_QUEUE"
		tmp=$(mktemp "$AUTO_SSL_QUEUE.XXXXXX")
		awk -F'|' -v u="$1" -v d="$2" '!($1 == u && $2 == d)' "$AUTO_SSL_QUEUE" > "$tmp"
		[ -n "$3" ] && echo "$1|$2|$3|$4|$5" >> "$tmp"
		chmod 640 "$tmp"
		mv -f "$tmp" "$AUTO_SSL_QUEUE"
	) 8> "$AUTO_SSL_LOCK"
}

# auto_ssl_enqueue USER DOMAIN: ask for a certificate as soon as DNS is ready.
# AUTO_LE='no' switches it off; CF_AUTO_LE='no' is the older name.
auto_ssl_enqueue() {
	[ "${AUTO_LE:-${CF_AUTO_LE:-yes}}" = 'no' ] && return 0
	auto_ssl_set "$1" "$2" "$(date +%s)" 0 0
	$BIN/v-log-action "$1" "Info" "SSL" "Automatic SSL certificate queued for $2 (waiting for DNS)."
}
