# No "#syntax=docker/dockerfile:1" directive on purpose: it makes BuildKit fetch the
# frontend image from Docker Hub on every build, so a flaky network breaks builds even
# when every layer is cached locally. Nothing here needs a newer frontend than the one
# built into BuildKit.

# Three stages, and both the shape and the order matter: frankenphp_base carries
# everything a request is served from — extensions, ini files, entrypoint, vendors —
# and frankenphp_dev and frankenphp_prod are siblings built from it, in that order. So
# the dev image still differs from prod only by what it adds, never by what it replaces,
# while neither sibling can invalidate the other's layers or make the other's work.
#
#   make build       -> ajajaj-app:dev  (target frankenphp_dev)
#   make build-prod  -> ajajaj-app:prod (target frankenphp_prod)

FROM dunglas/frankenphp:1-php8.4 AS frankenphp_upstream


FROM frankenphp_upstream AS frankenphp_base

WORKDIR /app

# hadolint ignore=DL3008
RUN apt-get update && apt-get install -y --no-install-recommends \
	acl \
	file \
	gettext \
	git \
	&& rm -rf /var/lib/apt/lists/*

# intl, opcache, pdo_pgsql and zip ship inside the PHP source tree (/usr/src/php/ext)
# and are compiled from it, so they never contact a registry and track whatever PHP the
# base image carries. A version on them would pin nothing, so none is written.
#
# @composer is a phar download, pinned so a rebuild gets the Composer the last one had.
RUN set -eux; \
	install-php-extensions \
		@composer-2.10.2 \
		intl \
		opcache \
		pdo_pgsql \
		zip \
	;

# apcu and redis are the two extensions here that PECL actually serves, so they are the
# two exposed to a PECL outage — which has stopped every rebuild of this project once
# already. See frankenphp/install-pecl-extension.sh for why a pinned version alone does
# not remove that exposure and a second source does.
COPY --link frankenphp/install-pecl-extension.sh /usr/local/bin/install-pecl-extension
RUN chmod +x /usr/local/bin/install-pecl-extension

RUN set -eux; \
	install-pecl-extension apcu \
		https://pecl.php.net/get/apcu-5.1.28.tgz \
		ca9c1820810a168786f8048a4c3f8c9e3fd941407ad1553259fb2e30b5f057bf \
		https://github.com/krakjoe/apcu/archive/refs/tags/v5.1.28.tar.gz \
		0e60ba9d0fa4021c57a70c071f3d8f71de236275d084e560d5959fec4edd8c32; \
	install-pecl-extension redis \
		https://pecl.php.net/get/redis-6.3.0.tgz \
		0d5141f634bd1db6c1ddcda053d25ecf2c4fc1c395430d534fd3f8d51dd7f0b5 \
		https://github.com/phpredis/phpredis/archive/refs/tags/6.3.0.tar.gz \
		cb8f81df1a275599e4f8ddcfec7e1f65ed1953e6f5673649149fd680ebff4cad \
		liblzf \
		https://github.com/nemequ/liblzf/archive/fb25820c3c0aeafd127956ae6c115063b47e459a.tar.gz \
		8e425b5bf7a569543e29cb4a16a913445d80c4efe83b371760ca798ca9b819ed

# https://getcomposer.org/doc/03-cli.md#composer-allow-superuser
ENV COMPOSER_ALLOW_SUPERUSER=1

ENV PHP_INI_SCAN_DIR=":$PHP_INI_DIR/app.conf.d"

ENV APP_ENV=prod
# Worker mode: boot the Symfony kernel once and keep it resident between requests.
ENV FRANKENPHP_CONFIG="import worker.Caddyfile"

# Read-only build artefacts (the compiled container) live outside /app/var, which is
# a volume. Kernel::getBuildDir() reads this; unset, Symfony puts them in cache_dir
# and the compiled container ends up on the writable volume with the cache pools.
ENV APP_BUILD_DIR=/app/build

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

###> recipes ###
###< recipes ###

# Numeric prefixes matter: PHP reads app.conf.d in lexical order, so 20-app.prod.ini
# is overridden by the dev stage's 30-app.dev.ini further down.
COPY --link frankenphp/conf.d/10-app.ini $PHP_INI_DIR/app.conf.d/
COPY --link frankenphp/conf.d/20-app.prod.ini $PHP_INI_DIR/app.conf.d/
# chmod applied as a RUN rather than via COPY --chmod, which requires BuildKit; this
# keeps the image buildable with the legacy builder too (DOCKER_BUILDKIT=0), the
# fallback when BuildKit cannot reach Docker Hub to resolve base-image metadata.
COPY --link frankenphp/docker-entrypoint.sh /usr/local/bin/docker-entrypoint
RUN chmod 755 /usr/local/bin/docker-entrypoint
COPY --link frankenphp/Caddyfile /etc/caddy/Caddyfile
COPY --link frankenphp/worker.Caddyfile /etc/caddy/worker.Caddyfile

ENTRYPOINT ["docker-entrypoint"]

HEALTHCHECK --start-period=60s CMD curl -f http://localhost:2019/metrics || exit 1
CMD [ "frankenphp", "run", "--config", "/etc/caddy/Caddyfile" ]

# Vendors install before the sources are copied so that a source-only change does
# not invalidate the (slow) dependency-install layer.
COPY --link composer.* symfony.* ./
RUN set -eux; \
	composer install --no-cache --prefer-dist --no-dev --no-autoloader --no-scripts --no-progress

# The shared stage ends here, and it ends before the source is copied — that is what
# keeps development cached. A layer invalidates every layer built on it, so while dev
# descended from the source copy it rebuilt its whole self on every commit, a ~22s
# Xdebug compile included, for steps that never read a source file.


FROM frankenphp_base AS frankenphp_dev

# Built from the base rather than from prod, so the source is never baked in — it
# arrives through the bind mount over /app anyway, which shadowed the prod copy and
# made it dead weight in this image. The two images still share one lineage: every
# layer prod serves a request from is a layer this stage also has.

ENV APP_ENV=dev
ENV APP_DEBUG=1
ENV XDEBUG_MODE=off

# Undo the prod-only worker mode: with the kernel resident, an edited file would
# not be picked up until the worker recycled.
ENV FRANKENPHP_CONFIG=""

# Silences three Caddy storage errors this stage would otherwise log on every start,
# because it drops to the host user below and both directories belong to root. See
# frankenphp/Caddyfile for why switching the writers off is the fix rather than
# granting write access. Prod sets neither and keeps writing both as root.
ENV CADDY_PERSIST_CONFIG="persist_config off"
ENV CADDY_STORAGE_CLEAN="storage_clean_interval off"

# For the engine-seam harness, not for this application, which targets PostgreSQL and
# connects through pdo_pgsql. compose.mariadb.yaml points the app at MariaDB so a port can
# be verified against it (docs/engine-seam-verification.md), and without the driver that
# harness cannot open a connection at all — it fails on its first database step with
# "could not find driver", long before reaching anything it means to test. Found by running
# it rather than by reading the compose file.
#
# In this stage rather than the base one because prod is a sibling of it: installed there,
# a driver the deployed image can never use would ship in it. The harness builds
# --target frankenphp_dev, so this is where it is needed and the only place it belongs.
RUN set -eux; \
	install-php-extensions pdo_mysql

RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

# Skippable because CI has no use for a step debugger and compiling it costs ~22s.
# It caches across commits now that this stage branches before the source copy, so the
# flag only pays on a build that misses the cache anyway. Default 1, so a developer
# gets Xdebug without asking.
ARG WITH_XDEBUG=1
RUN set -eux; \
	if [ "$WITH_XDEBUG" = "1" ]; then \
		install-pecl-extension xdebug \
			https://pecl.php.net/get/xdebug-3.5.3.tgz \
			f073de91bea046106abf4d6071c963ea71e58571df6ce58948ceca89d121cb2d \
			https://xdebug.org/files/xdebug-3.5.3.tgz \
			f073de91bea046106abf4d6071c963ea71e58571df6ce58948ceca89d121cb2d; \
	fi

# Development runs as a user whose UID/GID match the host's, so files written through
# the bind mount (var/cache, var/log, anything composer or bin/console creates) belong
# to the developer instead of root. Without this, every container write lands as
# root-owned and cannot be deleted from the host without sudo.
#
# Production keeps running as root: it has no bind mount, so nothing it writes ever
# reaches the host filesystem.
ARG USER_ID=1000
ARG GROUP_ID=1000
RUN set -eux; \
	if [ "$GROUP_ID" != "0" ]; then \
		if getent group "$GROUP_ID" > /dev/null; then \
			groupmod -n app "$(getent group "$GROUP_ID" | cut -d: -f1)"; \
		else \
			groupadd -g "$GROUP_ID" app; \
		fi; \
	fi; \
	if [ "$USER_ID" != "0" ]; then \
		if getent passwd "$USER_ID" > /dev/null; then \
			usermod -l app -d /home/app -m "$(getent passwd "$USER_ID" | cut -d: -f1)"; \
		else \
			useradd -u "$USER_ID" -g "$GROUP_ID" -m -s /bin/bash app; \
		fi; \
	fi; \
	mkdir -p /home/app/.composer /app/var /app/build; \
	chown -R "$USER_ID:$GROUP_ID" /home/app /app/var /app/build

ENV COMPOSER_HOME=/home/app/.composer

USER $USER_ID:$GROUP_ID

# Sorts after 20-app.prod.ini, so opcache.validate_timestamps and friends are
# switched back on for development.
COPY --link frankenphp/conf.d/30-app.dev.ini $PHP_INI_DIR/app.conf.d/

# No VOLUME /app/var here, and none inherited: it is declared in the prod stage, which
# this one no longer descends from. Not wanted locally either, where var/ arrives
# through the bind mount so that logs and the profiler cache stay readable from the host.

CMD [ "frankenphp", "run", "--config", "/etc/caddy/Caddyfile", "--watch" ]


# Last on purpose, and this is the only stage that reads the application source.
# The legacy builder (DOCKER_BUILDKIT=0, which the Makefile sets) executes every stage
# it reaches rather than only the one --target names, so a stage placed before the dev
# one is built by `make build` too: with prod first, every dev build paid for a prod
# cache warmup it then discarded. Ordered last, the builder stops before it.
FROM frankenphp_base AS frankenphp_prod

COPY --link . ./

# Warmed here, never at boot: a container that has to build its own cache starts
# slow, and a replica that fails to build it starts broken. cache:warmup writes the
# compiled container into APP_BUILD_DIR, leaving var/ for what changes at runtime.
RUN set -eux; \
	rm -Rf frankenphp/; \
	mkdir -p var/cache var/log "$APP_BUILD_DIR"; \
	composer dump-autoload --classmap-authoritative --no-dev; \
	composer dump-env prod; \
	composer run-script --no-dev post-install-cmd; \
	bin/console cache:warmup; \
	bin/check-api-docs.sh; \
	chmod +x bin/console; \
	sync;

# The two halves of Symfony's cache, deliberately kept apart:
#
#   /app/build  read-only  compiled container, warmed above, opcached, in the image
#   /app/var    writable   cache pools, logs, sessions — a volume, never opcached
#
# Symfony's kernel reference is explicit that cache_dir "must be writable at runtime",
# and framework-bundle puts the filesystem pools at %kernel.cache_dir%/pools/{system,app}.
# With the default getBuildDir() (which just returns getCacheDir()) the compiled
# container would sit in that same writable directory. Kernel::getBuildDir() reads
# APP_BUILD_DIR to split them.
#
# That split is what keeps opcache.validate_timestamps=0 honest: everything opcache
# caches is genuinely immutable, and everything mutable lives on the volume below.
VOLUME /app/var
