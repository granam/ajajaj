#!/usr/bin/env bash
# Reclaims Docker disk on drdplus.info. Run by docker-cleanup.timer, daily.
#
# Deliberately NOT `docker system prune -af`. Two things on this box would break:
#
#   * deploy.sh rolls back by starting the previously deployed tag, and explicitly does
#     not re-pull it ("a rollback targets an image that is by definition already here").
#     Pruning every unused image deletes exactly the rollback targets.
#   * The live stack's images are "unused" whenever a container is briefly stopped
#     during a deploy, so an untimed blanket prune can delete what is about to start.
#
# So: keep the deploy images young enough to roll back to, drop the rest.
set -euo pipefail

KEEP_DEPLOY_IMAGES=5   # current release plus four rollback targets
IMAGE_REPO=ghcr.io/granam/ajajaj

echo "=== before ==="
docker system df

# Build cache is pure derived data and the fastest-growing thing once CI runs here;
# nothing depends on a layer surviving, only on it being a cache hit when it does.
docker builder prune --force --filter 'until=168h'

# Dangling images: untagged leftovers of rebuilds, referenced by nothing.
docker image prune --force

# Stopped CI containers and their networks. Scoped to the CI project by label so a
# stopped *production* container is never in scope — the label is what makes this safe,
# not the timing.
docker container prune --force --filter 'label=com.docker.compose.project=ajajaj-ci'
docker network prune --force --filter 'label=com.docker.compose.project=ajajaj-ci'

# CI volumes, likewise label-scoped. The production volumes ajajaj_postgres-data and
# ajajaj_valkey-data carry the live database and must never match here.
docker volume ls --quiet --filter 'label=com.docker.compose.project=ajajaj-ci' \
    | xargs --no-run-if-empty docker volume rm --force

# Old deploy images, newest first, skipping the ones worth keeping. The currently
# running image is protected regardless of position: it is read from the live container
# rather than assumed to be the newest, because a rollback leaves an older tag running.
RUNNING_IMAGE="$(docker inspect ajajaj-app-1 --format '{{.Config.Image}}' 2>/dev/null || true)"

docker images "${IMAGE_REPO}" --format '{{.CreatedAt}}\t{{.Repository}}:{{.Tag}}' \
    | sort --reverse \
    | cut -f2 \
    | grep -v ':latest$' \
    | tail --lines "+$((KEEP_DEPLOY_IMAGES + 1))" \
    | while read -r image; do
        if [ "$image" = "$RUNNING_IMAGE" ]; then
            echo "keeping running image $image"
            continue
        fi
        echo "removing $image"
        docker image rm "$image" >/dev/null 2>&1 || true
    done

echo "=== after ==="
docker system df
