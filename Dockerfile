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
	composer install --no-cache --prefer-dist --no-dev --no-autoloader --no-scripts --no-progress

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
