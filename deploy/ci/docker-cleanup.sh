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

# Pruning while a build is in flight destroys the containerd leases that build is
# holding, and it dies with "failed to export layer: ... lease does not exist". The
# build cache and dangling-image prunes are what do it — they operate on exactly the
# intermediate layers a running build owns. Observed, not theorised: a hand-run cleanup
# killed a CI build at the same second.
#
# Waiting rather than pruning anyway: this timer runs daily and the disk it reclaims is
# not urgent, so losing one night's cleanup costs nothing, while losing a CI run costs
# someone their pull request.
# The check is on the runner's worker process rather than on a CI container, because
# the build phase is the vulnerable one and no ajajaj-ci-* container exists yet while
# it runs. Runner.Worker exists only for the duration of a job; Runner.Listener is the
# always-running service and would make this skip forever.
#
# Matched on the executable name, not with `pgrep -f`: the latter matches whole command
# lines, so any shell that merely mentions the pattern — this script being read, an
# admin's ssh command — counts as a running job, and the cleanup then skips every night
# without ever saying why.
if pgrep --exact 'Runner.Worker' >/dev/null 2>&1; then
    echo "a CI job is running; skipping cleanup until the next timer firing"
    exit 0
fi

# Both CI projects: the pull-request check runs as ajajaj-ci, and the manually
# dispatched engine-seam job as ajajaj-seams (it needs its own project so its teardown
# cannot reach the PR check's containers and volumes — see .github/workflows/engine-seams.yml).
# Matching only one of them would leave the other's stack unprotected here.
if docker ps --format '{{.Names}}' | grep --quiet --extended-regexp '^ajajaj-(ci|seams)-'; then
    echo "a CI stack is up; skipping cleanup until the next timer firing"
    exit 0
fi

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
docker container prune --force --filter 'label=com.docker.compose.project=ajajaj-seams'
docker network prune --force --filter 'label=com.docker.compose.project=ajajaj-seams'

# CI volumes, likewise label-scoped. The production volumes ajajaj_postgres-data and
# ajajaj_valkey-data carry the live database and must never match here.
#
# A volume belonging to a CI run happening right now is in use and cannot be removed;
# that is expected, not an error, so it must not abort the rest of this script. Without
# the guard `docker volume rm` exits 123 through xargs, `set -e` ends the run, and the
# deploy-image pruning below never happens — the cleanup would then quietly do nothing
# on exactly the busy days it is needed.
#
# Both CI projects again, and the seam job's are the ones that would otherwise
# accumulate: it runs rarely and tears its own volumes down, but a run killed midway
# leaves them behind with nothing else scoped to remove them.
for project in ajajaj-ci ajajaj-seams; do
    docker volume ls --quiet --filter "label=com.docker.compose.project=$project" \
        | while read -r volume; do
            docker volume rm "$volume" >/dev/null 2>&1 \
                || echo "skipping $volume, still in use"
        done
done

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
