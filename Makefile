.PHONY: run init up down restart logs bash var static static-only ecs phpstan composer-lint say-ok test build build-prod run-prod fixtures migrate

MAKEFLAGS += --no-print-directory # Suppress "Entering/Leaving directory ..." messages

run: init
	@PORT=$$(docker compose port app 80 2>/dev/null | cut -d: -f2); \
	MAILPIT=$$(docker compose port mailpit 8025 2>/dev/null | cut -d: -f2); \
	OPENSEARCH=$$(docker compose port opensearch 9200 2>/dev/null | cut -d: -f2); \
	echo "API http://localhost:$${PORT} · Mailpit http://localhost:$${MAILPIT} · OpenSearch http://localhost:$${OPENSEARCH}"

# Passed to the dev image build so the container writes files as the host user rather
# than root. direnv exports the same values; these defaults keep the Makefile working
# without it. Never 0 — running the dev container as root is what creates the
# undeletable root-owned var/cache this exists to prevent.
USER_ID ?= $(shell id -u)
GROUP_ID ?= $(shell id -g)
export USER_ID
export GROUP_ID

# DOCKER_BUILDKIT=0: BuildKit re-resolves base-image metadata against Docker Hub even
# when every layer is cached locally, so a flaky connection breaks an otherwise
# offline build. The legacy builder uses what is already there. Override with
# DOCKER_BUILDKIT=1 when a genuinely fresh pull is wanted.
DOCKER_BUILDKIT ?= 0
export DOCKER_BUILDKIT

init:
	which docker > /dev/null || (echo "Please install docker binary" && exit 1)
	[ -e .envrc ] || cp .envrc.dist .envrc
	@if command -v direnv > /dev/null 2>&1; then \
		direnv allow; \
	else \
		echo "direnv not installed — 'sf', 'composer' and 'php' will need the ./bin/ prefix."; \
		echo "See https://direnv.net/ ; then run 'direnv allow'."; \
	fi
	[ -e compose.override.yaml ] || cp compose.override.dist.yaml compose.override.yaml
	@docker image inspect ajajaj-app:dev > /dev/null 2>&1 || make build
	docker compose up -d --wait
	@make var

build:
	docker build --target frankenphp_dev --build-arg USER_ID=$(USER_ID) --build-arg GROUP_ID=$(GROUP_ID) -t ajajaj-app:dev .

build-prod:
	docker build --target frankenphp_prod -t ajajaj-app:prod .

# Runs the production image against the dev stack's backing services. The image is
# self-contained, so nothing is mounted — what runs here is what would run deployed.
run-prod: build-prod
	docker compose up -d --wait postgres valkey opensearch mailpit
	docker run --rm -it \
		--network ajajaj_default \
		-p "$${PROD_HOST_MAPPING_PORT:-19081}:80" \
		-e SERVER_NAME=:80 \
		-e DATABASE_URL="postgresql://ajajaj:ajajaj@postgres:5432/ajajaj?serverVersion=18&charset=utf8" \
		-e VALKEY_URL=redis://valkey:6379 \
		-e OPENSEARCH_URL=http://opensearch:9200 \
		ajajaj-app:prod

up:
	docker compose up -d --wait

down:
	docker compose down

restart:
	docker compose restart

logs:
	docker compose logs -f

# Wipes caches while preserving logs. Runs on the host, not in a container: the dev
# image runs as the host user, so these files are ours to delete. If this ever fails
# with "Permission denied", something wrote as root — fix that rather than adding
# sudo or chmod 0777 here, both of which only hide it.
var:
	rm -fr var/cache var/tmp
	mkdir -p var/log var/cache

bash:
	./bin/docker-bash

test:
	./bin/php vendor/bin/phpunit

migrate:
	./bin/sf doctrine:migrations:migrate --no-interaction

# Purges and reloads the development catalogue. The fixtures bundle is registered for
# dev and test only, so this command does not exist in prod — the guard is the bundle's
# registration, not a wrapper of our own.
fixtures:
	./bin/sf doctrine:fixtures:load --no-interaction

static: static-only

static-only:
	@make composer-lint
	@make say-ok

composer-lint:
	./bin/composer validate --no-check-lock

say-ok:
	@echo "✅ OK ✅"
