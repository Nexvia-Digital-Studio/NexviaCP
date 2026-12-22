#!/bin/bash
# Sandboxed docker stacks owned by customers (see lib/nexvia-customer-compose.py).
#
# The customer's compose file is never handed to root's docker client. It is
# resolved with the customer's own privileges, reduced to an allowlist and
# written as compose-<release>.json; every docker command uses that file.
#
# State ($HESTIA/data/users/<user>/deploy/<domain>/docker/, root only):
#   id  port  subnet  current  compose-<release>.json  src-<release>/

CUSTOMER_BUILDER='nexvia-customers'

customer_docker_dir() {
	echo "$HESTIA/data/users/$1/deploy/$2/docker"
}

customer_docker_enabled() {
	[ "$CUSTOMER_DOCKER" = 'yes' ] || [ "$1" = "${ROOT_USER:-admin}" ]
}

# customer_compose DIR RELEASE ARGS... (clean environment, no .env pick-up)
customer_compose() {
	local dir=$1 release=$2
	shift 2
	(cd / && env -i PATH="$PATH" HOME=/root docker compose --env-file /dev/null \
		-p "$(cat "$dir/id")" -f "$dir/compose-$release.json" "$@")
}

# Separate BuildKit instance: builds have a memory/CPU limit and cannot use
# other customers' local images as a base (FROM / COPY --from).
customer_docker_builder() {
	docker buildx version > /dev/null 2>&1 || {
		echo "Sunucuda docker buildx eklentisi yok" >&2
		return 1
	}
	docker buildx inspect "$CUSTOMER_BUILDER" > /dev/null 2>&1 && return 0
	docker buildx create --name "$CUSTOMER_BUILDER" --driver docker-container \
		--driver-opt "memory=${CUSTOMER_DOCKER_BUILD_MEMORY:-3g}" --driver-opt "memory-swap=${CUSTOMER_DOCKER_BUILD_MEMORY:-3g}" \
		--driver-opt cpu-period=100000 --driver-opt cpu-quota=200000 > /dev/null
}

# First free /28 of 10.213.0.0/16. Docker's own pools end after ~30 networks.
customer_docker_subnet() {
	local used a b
	used=$(cat "$HESTIA"/data/users/*/deploy/*/docker/subnet 2> /dev/null)
	for a in $(seq 0 255); do
		for b in $(seq 0 16 240); do
			grep -qxF "10.213.$a.$b/28" <<< "$used" || {
				echo "10.213.$a.$b/28"
				return 0
			}
		done
	done
	return 1
}

# Port answers HTTP below 500 and no container of the stack is down.
customer_docker_healthy() {
	local dir=$1 release=$2 port=$3 code bad deadline=$((SECONDS + 90))
	while [ "$SECONDS" -lt "$deadline" ]; do
		code=$(curl -s -o /dev/null -m 5 -w '%{http_code}' "http://127.0.0.1:$port/")
		if [ "$code" -ge 100 ] && [ "$code" -lt 500 ]; then
			bad=$(customer_compose "$dir" "$release" ps -a --format '{{.State}} {{.ExitCode}}' \
				| grep -cE '^(restarting|dead|exited [1-9])')
			[ "$bad" -eq 0 ] && return 0
		fi
		if customer_compose "$dir" "$release" ps -aq | xargs -r docker inspect -f '{{.RestartCount}}' \
			| grep -qE '^([3-9]|[0-9]{2,})$'; then
			echo "Konteyner sürekli kapanıyor" >&2
			return 1
		fi
		sleep 2
	done
	echo "Uygulama 90 saniye içinde yanıt vermedi (son HTTP kodu: $code)" >&2
	return 1
}
