#!/bin/sh
set -e

if [ "$1" = 'frankenphp' ] || [ "$1" = 'php' ] || [ "$1" = 'bin/console' ]; then

	# Dev mounts the source over /app, so vendors may be missing or stale on boot
	# and are installed here. The prod image has them baked in at build time and
	# must never install at startup: a container that builds itself starts slow,
	# and a replica that fails to build starts broken.
	if [ "$APP_ENV" != 'prod' ]; then
		if [ ! -f composer.json ]; then
			echo >&2 'ERROR: no composer.json in /app — is the source volume mounted?'
			exit 1
		fi
		composer install --prefer-dist --no-progress --no-interaction

		# A development key pair in var/jwt/, made once. Production never gets here: its keys
		# are injected (config/packages/lexik_jwt_authentication.yaml).
		bin/generate-jwt-keys.sh
	fi

	# Migrations run only where a console exists to run them. Deliberately skipped
	# in prod: schema changes belong in an explicit deploy step, not in the startup
	# of every replica, where N containers would race on the same migration.
	# Gated on the dbal command actually existing: without Doctrine installed there is
	# nothing to probe with, and the loop would burn its full timeout on every boot
	# before failing — which looks like an unreachable database rather than a missing
	# package.
	if [ "$APP_ENV" != 'prod' ] && [ -f bin/console ] && [ -n "${DATABASE_URL:-}" ] \
		&& php bin/console list dbal --format=txt > /dev/null 2>&1; then
		echo 'Waiting for database to be ready...'
		ATTEMPTS_LEFT_TO_REACH_DATABASE=60
		until [ $ATTEMPTS_LEFT_TO_REACH_DATABASE -eq 0 ] || DATABASE_ERROR=$(php bin/console dbal:run-sql -q "SELECT 1" 2>&1); do
			sleep 1
			ATTEMPTS_LEFT_TO_REACH_DATABASE=$((ATTEMPTS_LEFT_TO_REACH_DATABASE - 1))
			echo "Still waiting for database... $ATTEMPTS_LEFT_TO_REACH_DATABASE attempts left."
		done

		if [ $ATTEMPTS_LEFT_TO_REACH_DATABASE -eq 0 ]; then
			echo >&2 "The database is not up or not reachable:"
			echo >&2 "$DATABASE_ERROR"
			exit 1
		fi
		echo "The database is now ready and reachable."
	fi

	# Preloading pins the framework into shared memory for the process lifetime — the
	# single biggest win available in worker mode. Enabled here rather than in the ini
	# file because an unresolvable opcache.preload path is a startup fatal error, and
	# the container preload only exists after cache:warmup has run.
	#
	# Points at the generated container preload, NOT Symfony's config/preload.php
	# wrapper: that wrapper returns early for the cli/phpdbg/embed SAPIs, and the
	# preloading pass counts as one of them under FrankenPHP. Going through it loads
	# 1 script; going direct loads 416 (~5 MB) — measured, not assumed.
	# Globbed, not hardcoded: Symfony derives the container class name from the kernel's
	# namespace, so it is Ajajaj_KernelProdContainer today and something else after any
	# rename. A hardcoded name fails silently — preloading simply stops, and the only
	# symptom is a slower shop.
	CONTAINER_PRELOAD="$(ls "${APP_BUILD_DIR:-/app/var/cache}/$APP_ENV/"*_KernelProdContainer.preload.php 2>/dev/null | head -n 1)"
	if [ "$APP_ENV" = 'prod' ] && [ -n "$CONTAINER_PRELOAD" ]; then
		echo "opcache.preload=$CONTAINER_PRELOAD" > "$PHP_INI_DIR/app.conf.d/90-preload.ini"
	fi

	# Only root can set these, and only root needs to: the dev image runs as the host
	# user and already owns everything it writes through the bind mount.
	if [ -d var ] && [ "$(id -u)" = '0' ]; then
		setfacl -R -m u:www-data:rwX -m u:"$(whoami)":rwX var || true
		setfacl -dR -m u:www-data:rwX -m u:"$(whoami)":rwX var || true
	fi
fi

exec docker-php-entrypoint "$@"
