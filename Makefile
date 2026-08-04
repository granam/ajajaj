.PHONY: run init up down restart logs bash var static static-only ecs phpstan composer-lint say-ok test build build-prod run-prod

MAKEFLAGS += --no-print-directory # Suppress "Entering/Leaving directory ..." messages

run: init
	@PORT=$$(docker compose port app 80 2>/dev/null | cut -d: -f2); \
	MAILPIT=$$(docker compose port mailpit 8025 2>/dev/null | cut -d: -f2); \
	ELASTIC=$$(docker compose port elasticsearch 9200 2>/dev/null | cut -d: -f2); \
	echo "API http://localhost:$${PORT} · Mailpit http://localhost:$${MAILPIT} · Elasticsearch http://localhost:$${ELASTIC}"

init:
	which docker > /dev/null || (echo "Please install docker binary" && exit 1)
	if command -v direnv > /dev/null 2>&1; then \
		[ -e .envrc ] || cp .envrc.dist .envrc; \
		direnv allow; \
	fi
	[ -e compose.override.yaml ] || cp compose.override.dist.yaml compose.override.yaml
	[ -e .env ] || touch .env
	docker compose up -d --wait
	@make var

build:
	docker build --target frankenphp_dev -t ajajaj-app:dev .

build-prod:
	docker build --target frankenphp_prod -t ajajaj-app:prod .

# Runs the production image against the dev stack's backing services. The image is
# self-contained, so nothing is mounted — what runs here is what would run deployed.
run-prod: build-prod
	docker compose up -d --wait postgres valkey elasticsearch mailpit
	docker run --rm -it \
		--network ajajaj_default \
		-p "$${PROD_HOST_MAPPING_PORT:-19081}:80" \
		-e SERVER_NAME=:80 \
		-e DATABASE_URL="postgresql://ajajaj:ajajaj@postgres:5432/ajajaj?serverVersion=18&charset=utf8" \
		-e VALKEY_URL=redis://valkey:6379 \
		-e ELASTICSEARCH_URL=http://elasticsearch:9200 \
		ajajaj-app:prod

up:
	docker compose up -d --wait

down:
	docker compose down

restart:
	docker compose restart

logs:
	docker compose logs -f

# Wipes caches and tmp while preserving logs. The retry handles files left
# root-owned by a container run, which make the first removal fail.
var:
	docker compose run --rm --user=root --entrypoint=sh app -c 'rm -fr var/cache var/tmp || (sleep 0.3 && rm -fr var/cache var/tmp)'
	mkdir -p var/log
	chmod -R 0777 var

bash:
	./bin-docker/docker-bash

static: static-only

static-only:
	@make composer-lint
	@make say-ok

composer-lint:
	./bin-docker/composer validate --no-check-lock

say-ok:
	@echo "✅ OK ✅"
