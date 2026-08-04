#syntax=docker/dockerfile:1

# Production is the base image; development extends it. Every stage a request is
# served from in production is therefore also exercised in development — the dev
# image differs from prod only by what it adds on top, never by what it replaces.
#
#   make build       -> ajajaj-app:dev  (target frankenphp_dev)
#   make build-prod  -> ajajaj-app:prod (target frankenphp_prod)

FROM dunglas/frankenphp:1-php8.4 AS frankenphp_upstream


FROM frankenphp_upstream AS frankenphp_prod

WORKDIR /app

# hadolint ignore=DL3008
RUN apt-get update && apt-get install -y --no-install-recommends \
	acl \
	file \
	gettext \
	git \
	&& rm -rf /var/lib/apt/lists/*

RUN set -eux; \
	install-php-extensions \
		@composer \
		apcu \
		intl \
		opcache \
		pdo_pgsql \
		redis \
		zip \
	;

# https://getcomposer.org/doc/03-cli.md#composer-allow-superuser
ENV COMPOSER_ALLOW_SUPERUSER=1

ENV PHP_INI_SCAN_DIR=":$PHP_INI_DIR/app.conf.d"

ENV APP_ENV=prod
# Worker mode: boot the Symfony kernel once and keep it resident between requests.
ENV FRANKENPHP_CONFIG="import worker.Caddyfile"

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

###> recipes ###
###< recipes ###

# Numeric prefixes matter: PHP reads app.conf.d in lexical order, so 20-app.prod.ini
# is overridden by the dev stage's 30-app.dev.ini further down.
COPY --link frankenphp/conf.d/10-app.ini $PHP_INI_DIR/app.conf.d/
COPY --link frankenphp/conf.d/20-app.prod.ini $PHP_INI_DIR/app.conf.d/
COPY --link --chmod=755 frankenphp/docker-entrypoint.sh /usr/local/bin/docker-entrypoint
COPY --link frankenphp/Caddyfile /etc/caddy/Caddyfile
COPY --link frankenphp/worker.Caddyfile /etc/caddy/worker.Caddyfile

ENTRYPOINT ["docker-entrypoint"]

HEALTHCHECK --start-period=60s CMD curl -f http://localhost:2019/metrics || exit 1
CMD [ "frankenphp", "run", "--config", "/etc/caddy/Caddyfile" ]

# Vendors install before the sources are copied so that a source-only change does
# not invalidate the (slow) dependency-install layer.
COPY --link composer.* symfony.* ./
RUN set -eux; \
	if [ -f composer.json ]; then \
		composer install --no-cache --prefer-dist --no-dev --no-autoloader --no-scripts --no-progress; \
	fi

COPY --link . ./

# Baked into the image, never at boot: a container that has to build its own cache
# starts slow, and a replica that fails to build it starts broken.
RUN set -eux; \
	rm -Rf frankenphp/; \
	mkdir -p var/cache var/log; \
	if [ -f composer.json ]; then \
		composer dump-autoload --classmap-authoritative --no-dev; \
		composer dump-env prod; \
		composer run-script --no-dev post-install-cmd; \
		chmod +x bin/console; \
	fi; \
	sync;

# var/ is the part of the image that is NOT immutable: Symfony writes logs, sessions
# and — per its own kernel reference — cache_dir itself, which "must be writable at
# runtime". framework-bundle puts the filesystem cache pools at
# %kernel.cache_dir%/pools/{system,app}, i.e. inside var/cache/prod alongside the
# compiled container. So a warmed var/cache/prod is NOT read-only by default.
#
# Declaring the volume keeps those runtime writes off the container's writable layer.
# What makes opcache.validate_timestamps=0 safe is narrower: the PHP *sources* under
# /app are baked at build time and never rewritten.
#
# The clean split is kernel.build_dir (read-only, compiled container, baked into the
# image) vs kernel.cache_dir (writable, cache pools, on this volume). getBuildDir()
# returns getCacheDir() unless the kernel overrides it, so that override has to be
# written when the Symfony skeleton is installed — see README.
VOLUME /app/var


FROM frankenphp_prod AS frankenphp_dev

# The source is bind-mounted over /app in development, so the copy baked into the
# prod stage above is shadowed. It stays in the image deliberately: it keeps the
# two images one lineage rather than two, and costs only layer size locally.

ENV APP_ENV=dev
ENV APP_DEBUG=1
ENV XDEBUG_MODE=off

# Undo the prod-only worker mode: with the kernel resident, an edited file would
# not be picked up until the worker recycled.
ENV FRANKENPHP_CONFIG=""

RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

RUN set -eux; \
	install-php-extensions \
		xdebug \
	;

# Sorts after 20-app.prod.ini, so opcache.validate_timestamps and friends are
# switched back on for development.
COPY --link frankenphp/conf.d/30-app.dev.ini $PHP_INI_DIR/app.conf.d/

# VOLUME /app/var is inherited from the prod stage. It is not repeated — and not
# wanted locally, where var/ arrives through the bind mount so that logs and the
# profiler cache stay readable from the host.

CMD [ "frankenphp", "run", "--config", "/etc/caddy/Caddyfile", "--watch" ]
