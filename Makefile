.PHONY: run init up down restart logs bash var static ecs phpstan preview-rector fix lint-yaml lint-composer audit-composer validate-schema say-ok test build build-prod run-prod fixtures migrate create-migration check-missing-migrations check-empty-migrations check-no-final ci init-test clean-cache warm-prod-cache check-api-docs check-doc-links check-doc-badges sync-doc-snippets check-external-links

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
	[ -e .env ] || cp .env.dist .env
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

# WITH_XDEBUG=0 skips the step debugger, which CI has no use for and which costs ~22s
# to compile. Kept for a cold cache — a fresh runner, or a change to the layers below it.
WITH_XDEBUG ?= 1
export WITH_XDEBUG

build:
	docker build --target frankenphp_dev --build-arg USER_ID=$(USER_ID) --build-arg GROUP_ID=$(GROUP_ID) --build-arg WITH_XDEBUG=$(WITH_XDEBUG) -t ajajaj-app:dev .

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

# Deletes the compiled containers outright rather than running cache:clear.
#
# cache:clear rebuilds a container from the *current* configuration, but it does not
# reliably evict one compiled against a different dependency set — installing a package
# that changes how services are wired (a new property-info extractor, say) leaves a stale
# container that keeps answering with the old wiring. That cost hours here once: the test
# environment kept publishing an outdated OpenAPI schema while dev published the correct
# one, and every symptom pointed somewhere else.
clean-cache:
	rm -fr var/cache build

bash:
	./bin/docker-bash

test:
	./bin/php vendor/bin/phpunit

# Everything CI runs, from nothing. Deliberately starts by throwing away both compiled
# containers and rebuilding the image, so a green run means the code is good rather than
# that some cached artefact still happens to fit it.
ci: clean-cache check-doc-links check-doc-badges build init-test test static check-missing-migrations check-empty-migrations warm-prod-cache check-api-docs

# Rebuilds the test environment from scratch: fresh container, fresh schema, fresh
# fixtures. tests/bootstrap.php also migrates, but doing it here means `make ci` fails on
# a broken migration before a single test runs, rather than inside PHPUnit's bootstrap
# where the error is harder to read.
init-test:
	./bin/sf --env=test doctrine:database:create --if-not-exists
	./bin/sf --env=test ajajaj:migrations:reset --no-interaction
	./bin/sf --env=test doctrine:fixtures:load --no-interaction

# Warms the production container without the test variables the suite compiles it with.
# These are still the development settings, not the server's.
#
# APP_DEBUG=0 is explicit because the dev compose override sets APP_DEBUG=1 in the
# container's environment. Without it this warms a *debug* prod container — which compiles
# a different service set, so the check would quietly stop testing what deploys.
warm-prod-cache:
	./bin/docker-bash -c 'APP_ENV=prod APP_DEBUG=0 php bin/console cache:warmup'

# From a fresh container: with APP_DEBUG=0 an existing one is reused as it is, however old.
check-api-docs:
	rm -fr var/cache/prod build/prod
	./bin/docker-bash -c 'APP_ENV=prod APP_DEBUG=0 bin/check-api-docs.sh'

# The image is pinned by digest: a tag can be moved, and this runs in every `make ci`.
LYCHEE = docker run --rm --user $(USER_ID):$(GROUP_ID) -v "$(CURDIR):/input" -w /input \
	lycheeverse/lychee@sha256:eaff3e0a13603c9a701accfcc84f44158bb77bf36ecfa4622b626056c3463892 \
	--no-progress README.md CLAUDE.md 'docs/**/*.md' 'documentation/**/*.md'

# Every relative link and #anchor in the Markdown, with no network: what the build decides.
check-doc-links:
	$(LYCHEE) --offline

# The outside world, which a pull request cannot fix: run weekly by its own workflow.
check-external-links:
	$(LYCHEE) --cache --max-cache-age 6d

check-doc-badges:
	tests/Docs/check-doc-badges-test.sh
	bin/check-doc-badges.sh

# Refills every quoted code block in documentation/ from the file it names.
sync-doc-snippets:
	./bin/php bin/sync-doc-snippets.php

migrate:
	./bin/sf ajajaj:migrations:continue

# Writes a migration holding the difference between the entities and a fully-migrated
# database, then deletes it again when that difference is empty — an empty file is the
# answer "nothing to migrate", not a migration to commit.
#
# Runs against the test database because it resets it first: generating a diff from a
# database that is behind the migrations would describe the gap between the entities and
# whatever state the dev database happens to be in.
create-migration:
	./bin/sf --env=test ajajaj:migrations:reset --no-interaction
	./bin/sf --env=test ajajaj:migrations:create structures rename-me
	@find ./migrations/structures -type f -name '*-rename-me.sql' -empty -exec echo 'No entity changes; removing empty {}' \;
	@find ./migrations/structures -type f -name '*-rename-me.sql' -empty -delete

# Fails when an entity change has no migration behind it. The same check as
# create-migration, but as a gate rather than a generator.
check-missing-migrations:
	./bin/sf --env=test doctrine:database:create --if-not-exists
	./bin/docker-bash bin/check-missing-migrations.sh

# The other direction: a committed migration that runs no SQL. Needs no database, so it
# is not grouped with the check above — it reads the files and nothing else.
check-empty-migrations:
	./bin/docker-bash bin/check-empty-migrations.sh

# Purges and reloads the development catalogue. The fixtures bundle is registered for
# dev and test only, so this command does not exist in prod — the guard is the bundle's
# registration, not a wrapper of our own.
fixtures:
	./bin/sf doctrine:fixtures:load --no-interaction

# Every check that can fail a build without running the application. `make ci` calls
# this, so a tool added here is a tool CI runs — there is no second entry point to
# remember.
#
# Ordered cheapest-first: a syntax or config error should not wait behind PHPStan.
static:
	@make lint-composer
	@make lint-yaml
	@make check-no-final
	@make ecs
	@make validate-schema
	@make phpstan
	@make audit-composer
	@make say-ok

lint-composer:
	./bin/composer validate --no-check-lock

# A known-vulnerable dependency fails the build rather than waiting for someone to look.
# --locked audits what is actually installed, not what the constraints would allow.
audit-composer:
	./bin/composer audit --locked

# config/ is where a typo costs the most: a malformed service file only surfaces when the
# container compiles, which in prod is during a deploy.
lint-yaml:
	./bin/sf lint:yaml config --parse-tags

# CLAUDE.md forbids `final`.
check-no-final:
	./bin/docker-bash bin/check-no-final.sh

# Check mode. `make fix` is what rewrites.
ecs:
	./bin/php vendor/bin/ecs check --no-progress-bar

# Fails when the entities and the database describe different schemas — the one check that
# catches mapping drift, which nothing else here looks for. It needs a migrated database,
# which `make ci` has by this point via init-test.
#
# Believable only because the catalogue's code sequences are declared rather than ignored:
# they are created at runtime and map to no entity, so this command used to report
# `DROP SEQUENCE product_code_seq CASCADE` on every database that had created a product,
# and a validator that always fails is one nobody reads.
validate-schema:
	./bin/sf --env=test doctrine:schema:validate

# Level 9 with a baseline that holds only test code; see phpstan.dist.neon. The container
# XML it reads is a build artefact, so this needs the test cache warmed — which `make ci`
# has already done by the time it gets here, via init-test.
phpstan:
	./bin/php vendor/bin/phpstan analyse --memory-limit=1G --no-progress

# Applies what the checkers can fix on their own: formatting, then Rector's safe rules.
# Deliberately not part of `make static` — a check that rewrites code is not a check.
#
# `--clear-cache` because Rector's cache tracks the config per file *path*: a run pointed at
# a different config file reuses entries warmed by another rule set and reports files
# unchanged that the new rules would rewrite. ~6s against ~0.4s, and never on a build.
fix:
	./bin/php vendor/bin/ecs check --fix --no-progress-bar
	./bin/php vendor/bin/rector process --no-progress-bar --clear-cache

# What `make fix` would do, without doing it. Uncached for the same reason.
preview-rector:
	./bin/php vendor/bin/rector process --dry-run --no-progress-bar --clear-cache

say-ok:
	@echo "✅ OK ✅"
