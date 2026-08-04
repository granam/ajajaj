#!/usr/bin/env bash
#
# Deploys one image tag on the server. Invoked over SSH by the Deploy workflow, and
# safe to run by hand:
#
#     IMAGE=ghcr.io/granam/ajajaj:<sha> bash /srv/ajajaj/deploy.sh
#
# Idempotent: re-running with the same IMAGE is a no-op beyond a container recreate.

set -euo pipefail

DEPLOY_PATH="${DEPLOY_PATH:-/srv/ajajaj}"
IMAGE="${IMAGE:?IMAGE must be set, e.g. ghcr.io/granam/ajajaj:<sha>}"

cd "$DEPLOY_PATH"

if [ ! -f .env ]; then
	echo "ERROR: $DEPLOY_PATH/.env is missing — it holds APP_SECRET and the database" >&2
	echo "credentials, and is created once by setup-server.sh (never by this script)." >&2
	exit 1
fi

# Writes AJAJAJ_IMAGE into .env so that compose resolves it for every later command
# too — `docker compose logs` on this server must work without the deploy variables.
set_deployed_image() {
	local image="$1"
	local tmp
	tmp="$(mktemp)"
	grep -v '^AJAJAJ_IMAGE=' .env > "$tmp" || true
	echo "AJAJAJ_IMAGE=$image" >> "$tmp"
	cat "$tmp" > .env
	rm -f "$tmp"
}

# What is live right now, so a failed deploy can go back to it. Empty on the first
# deploy, which is handled below.
PREVIOUS_IMAGE="$(grep '^AJAJAJ_IMAGE=' .env 2>/dev/null | cut -d= -f2- || true)"

if [ -n "${GHCR_TOKEN:-}" ]; then
	echo "$GHCR_TOKEN" | docker login ghcr.io -u "${GHCR_USER:?}" --password-stdin
fi

# Only pull what is not already here. A rollback targets an image that is by
# definition already local, and pulling it would fail once it has been pruned from the
# registry — or, for a locally loaded image, fail immediately.
if docker image inspect "$IMAGE" > /dev/null 2>&1; then
	echo "==> $IMAGE already present locally, not pulling"
else
	echo "==> Pulling $IMAGE"
	AJAJAJ_IMAGE="$IMAGE" docker compose pull app
fi

set_deployed_image "$IMAGE"

echo "==> Starting $IMAGE"
if docker compose up -d --wait --wait-timeout 180; then
	echo "==> Healthy: $IMAGE"
else
	echo "!! Deploy failed health check" >&2
	docker compose ps >&2 || true
	for service in app postgres valkey; do
		echo "---- $service ----" >&2
		docker compose logs --tail=30 "$service" >&2 || true
	done

	if [ -n "$PREVIOUS_IMAGE" ] && [ "$PREVIOUS_IMAGE" != "$IMAGE" ]; then
		echo "==> Rolling back to $PREVIOUS_IMAGE" >&2
		set_deployed_image "$PREVIOUS_IMAGE"
		docker compose up -d --wait --wait-timeout 180 || {
			echo "!! Rollback ALSO failed — the site is down, needs a human" >&2
			exit 1
		}
		echo "==> Rolled back to $PREVIOUS_IMAGE" >&2
	else
		echo "!! No previous image to roll back to" >&2
	fi
	exit 1
fi

# Only dangling images. A blanket `docker system prune -a` would also drop the
# previous release, which is exactly what a rollback needs.
docker image prune -f > /dev/null 2>&1 || true

echo "==> Deployed $IMAGE"
