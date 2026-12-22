#!/bin/bash
# Server-side authentication for web domains deployed from private org repos.
#
# GITHUB_TOKEN must never reach the customer's home: the site's PHP and its
# owner can read everything there. Root therefore fetches into a root-only
# mirror and hands the domain user a token-free git bundle to fetch from.

NEXVIA_GIT_MIRRORS=/var/lib/nexvia-git

# Remove credentials embedded in a URL (scheme://secret@host).
git_url_strip_auth() {
	printf '%s' "$1" | sed -E 's#(://)[^/@]+@#\1#'
}

# True only for https URLs of a repository owned by GITHUB_ORG.
is_org_repo_url() {
	local url="${1,,}" name
	[ -n "$GITHUB_ORG" ] && [[ "$url" == "https://github.com/${GITHUB_ORG,,}/"* ]] || return 1
	name="${url#https://github.com/"${GITHUB_ORG,,}"/}"
	name="${name%/}"
	[[ "$name" =~ ^[a-z0-9._-]+$ ]]
}

# make_org_bundle USER DOMAIN REPO_URL BRANCH
# Prints the path of a bundle holding BRANCH, readable by USER only. The caller
# removes it. Git's own error goes to stderr on failure.
make_org_bundle() (
	user=$1 domain=$2 url=$3 branch=$4
	[ -n "$GITHUB_TOKEN" ] || {
		echo "fatal: GITHUB_TOKEN is not configured" >&2
		exit 1
	}
	umask 077
	mirror="$NEXVIA_GIT_MIRRORS/$user/$domain.git"
	mkdir -p "$mirror" && git init -q --bare "$mirror" || exit 1
	exec 9> "$mirror/nexvia.lock"
	flock 9
	askpass=$(mktemp) || exit 1
	trap 'rm -f "$askpass"' EXIT
	printf '#!/bin/sh\ncase "$1" in Username*) echo x-access-token ;; *) printf "%%s\\n" "$NEXVIA_GIT_TOKEN" ;; esac\n' > "$askpass"
	chmod 700 "$askpass"
	# The token travels in the environment only: not in argv, not in any config.
	NEXVIA_GIT_TOKEN="$GITHUB_TOKEN" GIT_ASKPASS="$askpass" GIT_TERMINAL_PROMPT=0 \
		git -C "$mirror" -c credential.helper= fetch -q --prune "$url" '+refs/heads/*:refs/heads/*' || exit 1
	bundle=$(mktemp /tmp/nexvia-git.XXXXXX) || exit 1
	if ! git -C "$mirror" bundle create -q "$bundle" "refs/heads/$branch" || ! chown "$user" "$bundle"; then
		rm -f "$bundle"
		exit 1
	fi
	printf '%s\n' "$bundle"
)
