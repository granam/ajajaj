# Shared helper for the host-side docker wrappers in this directory. Sourced, not run.

if [ -t 1 ]; then
	DC_INTERACTIVITY=""
else
	DC_INTERACTIVITY="-T"
fi

# Run as the invoking host user, not the image's baked-in default. The dev image is
# built with USER_ID/GROUP_ID, but that is fixed at build time — if the image was built
# elsewhere, or the host UID is not 1000, anything these wrappers write through the
# bind mount would land under the wrong owner. Passing --user makes it correct for
# whoever actually runs the command.
DC_USER="$(id -u):$(id -g)"

# The app container is long-lived, so exec into the running one when possible; `run`
# spawns a throwaway container and is only the fallback for a stopped stack.
function docker_compose_exec_or_run {
	local entrypoint="$1"
	shift
	if [ "$(docker compose ps --status=running --services 2>/dev/null | grep --count '^app$')" -gt 0 ]; then
		docker compose exec $DC_INTERACTIVITY --user="$DC_USER" --workdir=/app app "$entrypoint" "$@"
	else
		docker compose run --rm $DC_INTERACTIVITY --user="$DC_USER" --entrypoint="$entrypoint" --workdir=/app app "$@"
	fi
}
