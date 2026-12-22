#!/bin/bash

#===========================================================================#
#                                                                           #
# NexviaCP - Cloudflare Function Library                                    #
#                                                                           #
#===========================================================================#

# All zones live in the server owner's Cloudflare account. Customers can add
# any name as a web domain, so a customer's domain may only change
#   - zones this panel created for that customer (CF_ZONES_CONF), and
#   - records that point to this server.

CF_ZONES_CONF="$HESTIA/data/cloudflare-zones.conf"

# cf_api METHOD ENDPOINT [JSON]
# The token goes through stdin: argv is readable via /proc.
cf_api() {
	{
		printf 'header = "Authorization: Bearer %s"\n' "$CF_API_TOKEN"
		printf 'header = "Content-Type: application/json"\n'
	} | curl --silent --show-error --max-time 30 -K - \
		--request "$1" "${CF_API_URL:-https://api.cloudflare.com/client/v4}$2" ${3:+--data "$3"}
}

# cf_find_zone NAME: closest zone at or above NAME.
# Sets zone_id and zone_name. Returns 1 when there is none, 2 when the API failed.
cf_find_zone() {
	local cur="$1" answer
	zone_id='' zone_name=''
	while [[ "$cur" == *.* ]]; do
		answer=$(cf_api GET "/zones?name=$cur")
		[ "$(jq -r '.success // false' <<< "$answer" 2> /dev/null)" = 'true' ] || return 2
		zone_id=$(jq -r '.result[0].id // empty' <<< "$answer")
		if [ -n "$zone_id" ]; then
			zone_name="$cur"
			return 0
		fi
		cur="${cur#*.}"
	done
	return 1
}

# Owner of a web domain; empty when it is not hosted here.
cf_domain_owner() {
	local file
	file=$(grep -lF "DOMAIN='$1' " "$HESTIA"/data/users/*/web.conf 2> /dev/null | head -n1)
	[ -n "$file" ] && basename "$(dirname "$file")"
}

# Domains hosted before this file existed keep their Cloudflare automation.
# EXCEPT is the domain that is being added right now.
cf_init_zones_conf() {
	[ -e "$CF_ZONES_CONF" ] && return
	local file owner name tmp
	tmp=$(mktemp "$CF_ZONES_CONF.XXXXXX")
	for file in "$HESTIA"/data/users/*/web.conf; do
		[ -f "$file" ] || continue
		owner=$(basename "$(dirname "$file")")
		sed -n "s/^DOMAIN='\([^']*\)' .*/\1/p" "$file" | while read -r name; do
			[ "$name" = "$1" ] || echo "ZONE='$name' USER='$owner' CREATED='no'"
		done
	done > "$tmp"
	chmod 600 "$tmp"
	mv -f "$tmp" "$CF_ZONES_CONF"
}

# cf_zone_allowed OWNER ZONE_NAME
# Root/admin calls (no owner) and CF_TRUSTED=yes from the shell may use any zone.
cf_zone_allowed() {
	[ -z "$1" ] || [ "$1" = "$ROOT_USER" ] || [ "$1" = 'admin' ] || [ "$CF_TRUSTED" = 'yes' ] && return 0
	grep -qF "ZONE='$2' USER='$1' " "$CF_ZONES_CONF" 2> /dev/null
}

cf_register_zone() {
	cf_forget_zone "$1"
	echo "ZONE='$1' USER='$2' CREATED='yes'" >> "$CF_ZONES_CONF"
	chmod 600 "$CF_ZONES_CONF"
}

cf_forget_zone() {
	[ -f "$CF_ZONES_CONF" ] && sed -i "/^ZONE='${1//./\\.}' /d" "$CF_ZONES_CONF"
	return 0
}

# is_cf_zone_free USER NAME[,NAME]: refuse names inside zones of this server
# that do not belong to USER; a wildcard record there would hand them traffic.
is_cf_zone_free() {
	local name
	[ "$DNS_API_PROVIDER" = 'cloudflare' ] && [ -n "$CF_API_TOKEN" ] || return 0
	cf_init_zones_conf ''
	for name in ${2//,/ }; do
		[ "$name" = 'none' ] && continue
		if cf_find_zone "$name" && ! cf_zone_allowed "$1" "$zone_name"; then
			check_result "$E_FORBIDEN" "$zone_name bu sunucunun yönettiği bir alan adı; $name eklenemez"
		fi
	done
}

# Public addresses of this server, one per line.
cf_server_ips() {
	local file nat
	for file in "$HESTIA"/data/ips/*; do
		[ -f "$file" ] || continue
		basename "$file"
		nat=$(sed -n "s/^NAT='\([^']*\)'.*/\1/p" "$file")
		[ -n "$nat" ] && echo "$nat"
	done
}

# cf_public_ip IP: the address visitors use (NAT)
cf_public_ip() {
	local nat
	nat=$(sed -n "s/^NAT='\([^']*\)'.*/\1/p" "$HESTIA/data/ips/$1" 2> /dev/null)
	echo "${nat:-$1}"
}

# cf_create_zone NAME OWNER: sets zone_id; prints nothing. Returns 1 on failure (cf_error).
cf_create_zone() {
	local account answer ns_list
	account="$CF_ACCOUNT_ID"
	[ -n "$account" ] || account=$(cf_api GET "/zones?per_page=1" | jq -r '.result[0].account.id // empty')
	[ -n "$account" ] || account=$(cf_api GET "/accounts?per_page=1" | jq -r '.result[0].id // empty')
	cf_error='cannot resolve Cloudflare account ID'
	[ -n "$account" ] || return 1

	answer=$(cf_api POST "/zones" "$(jq -nc --arg n "$1" --arg a "$account" '{name:$n, account:{id:$a}, type:"full"}')")
	if [ "$(jq -r '.success // false' <<< "$answer" 2> /dev/null)" != 'true' ]; then
		cf_error=$(jq -r '.errors[0].message // "unknown Cloudflare API error"' <<< "$answer" 2> /dev/null)
		return 1
	fi
	zone_id=$(jq -r '.result.id' <<< "$answer")
	zone_name="$1"
	cf_register_zone "$1" "${2:-$ROOT_USER}"

	ns_list=$(jq -r '[.result.name_servers[]?] | join(", ")' <<< "$answer")
	[ -n "$ns_list" ] || return 0
	$BIN/v-log-action "system" "Info" "DNS" "Cloudflare zone $1 created, assigned NS: $ns_list"
	local target
	for target in $(printf '%s\n' "${ROOT_USER:-admin}" "$2" | sort -u); do
		$BIN/v-add-user-notification "$target" "Nameserver yönlendirmesi: $1" "Domain kayıt firmanızda nameserver adreslerini şu şekilde güncelleyin:<br><strong>$ns_list</strong><br>DNS'i başka yerde yönetecekseniz bunun yerine A kaydını $(cf_server_ips | tail -n1) yapın." "warning" > /dev/null 2>&1
	done
	$BIN/v-send-sys-notification "[DNS Yönlendirmesi] Cloudflare NS Atandı: $1" \
		"Yeni domain için Cloudflare DNS alanı (zone) oluşturuldu.\n\nDomain: $1\nNameserver adresleri:\n$ns_list\n\nDomain kayıt firmasında (registrar) NS kayıtları bu adreslerle güncellenmeli." \
		"WARNING" "" "dns_ns_assigned" \
		"$(jq -nc --arg d "$1" --arg ns "$ns_list" '{service:"Cloudflare DNS",status:"NS_DELEGATION_REQUIRED",domain:$d,name_servers:$ns}')" > /dev/null 2>&1 &
	return 0
}

# cf_add_record NAME TYPE CONTENT PROXIED [PRIORITY]: keeps an existing record.
cf_add_record() {
	local answer existing
	answer=$(cf_api GET "/zones/$zone_id/dns_records?type=$2&name=$1")
	if [ "$2" = 'MX' ]; then
		existing=$(jq -r --arg c "$3" '.result[]? | select(.content == $c) | .content' <<< "$answer" | head -n1)
	else
		existing=$(jq -r '.result[0].content // empty' <<< "$answer")
	fi
	if [ -n "$existing" ]; then
		[ "$existing" = "$3" ] || $BIN/v-log-action "system" "Warning" "DNS" "Cloudflare $2 record of $1 is $existing, not $3; left unchanged."
		return 0
	fi
	answer=$(cf_api POST "/zones/$zone_id/dns_records" "$(jq -nc --arg n "$1" --arg t "$2" --arg c "$3" \
		--argjson p "$4" --argjson prio "${5:-null}" \
		'{type:$t, name:$n, content:$c, ttl:1, proxied:$p} + (if $prio then {priority:$prio} else {} end)')")
	if [ "$(jq -r '.success // false' <<< "$answer" 2> /dev/null)" != 'true' ]; then
		$BIN/v-log-action "system" "Warning" "DNS" "Cloudflare record create failed for $1 ($2): $(jq -r '.errors[0].message // "API error"' <<< "$answer" 2> /dev/null)"
		return 1
	fi
}

# cf_delete_records NAME TYPE CONTENT...: delete only records with one of CONTENT.
cf_delete_records() {
	local name="$1" type="$2" id wanted rc=0
	shift 2
	wanted=$(printf '%s\n' "$@" | jq -R . | jq -sc .)
	for id in $(cf_api GET "/zones/$zone_id/dns_records?type=$type&name=$name" \
		| jq -r --argjson w "$wanted" '.result[]? | select(.content as $c | $w | index($c)) | .id'); do
		[ "$(cf_api DELETE "/zones/$zone_id/dns_records/$id" | jq -r '.success // false')" = 'true' ] || rc=1
	done
	return $rc
}

# Orange cloud for web records unless switched off.
cf_proxied_default() {
	case "$CF_PROXY_RECORDS_DEFAULT" in
		false | no) echo false ;;
		*) echo true ;;
	esac
}
