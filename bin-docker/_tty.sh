if [ -t 1 ]; then
	DC_INTERACTIVITY=""
else
	DC_INTERACTIVITY="-T"
fi

function docker_compose_run {
	docker compose run --rm $DC_INTERACTIVITY "$@"
}

function docker_compose_exec {
	docker compose exec $DC_INTERACTIVITY "$@"
}

# The app container is long-lived, so `exec` into the running one when possible;
# `run` spawns a throwaway container and is only a fallback for a stopped stack.
function docker_compose_exec_or_run {
	local entrypoint="$1"
	shift
	if [ "$(docker compose ps --status=running --services | grep --count '^app$')" -gt 0 ]; then
		docker_compose_exec --workdir=/app app "$entrypoint" "$@"
	else
		docker_compose_run --entrypoint="$entrypoint" --workdir=/app app "$@"
	fi
}
