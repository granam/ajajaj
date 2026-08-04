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
	fi

	# Migrations run only where a console exists to run them. Deliberately skipped
	# in prod: schema changes belong in an explicit deploy step, not in the startup
	# of every replica, where N containers would race on the same migration.
	if [ "$APP_ENV" != 'prod' ] && [ -f bin/console ] && [ -n "${DATABASE_URL:-}" ]; then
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
	# single biggest win available in worker mode. It is enabled here rather than in
	# the ini file because an unresolvable opcache.preload path is a startup fatal
	# error, and config/preload.php exists only after Symfony has been installed.
	if [ "$APP_ENV" = 'prod' ] && [ -f config/preload.php ]; then
		echo 'opcache.preload=/app/config/preload.php' > "$PHP_INI_DIR/app.conf.d/90-preload.ini"
	fi

	if [ -d var ]; then
		setfacl -R -m u:www-data:rwX -m u:"$(whoami)":rwX var || true
		setfacl -dR -m u:www-data:rwX -m u:"$(whoami)":rwX var || true
	fi
fi

exec docker-php-entrypoint "$@"
