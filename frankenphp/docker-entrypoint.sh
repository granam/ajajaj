#!/bin/sh
set -e

if [ "$1" = 'frankenphp' ] || [ "$1" = 'php' ] || [ "$1" = 'bin/console' ]; then
	# Installing the project for the first time
	if [ ! -f composer.json ]; then
		echo >&2 'ERROR: no composer.json found in /app - is the source volume mounted?'
		exit 1
	fi

	if [ "$APP_ENV" != 'prod' ]; then
		composer install --prefer-dist --no-progress --no-interaction
	fi

	if grep -q ^DATABASE_URL= .env 2>/dev/null || [ -n "$DATABASE_URL" ]; then
		echo 'Waiting for database to be ready...'
		ATTEMPTS_LEFT_TO_REACH_DATABASE=60
		until [ $ATTEMPTS_LEFT_TO_REACH_DATABASE -eq 0 ] || DATABASE_ERROR=$(php bin/console dbal:run-sql -q "SELECT 1" 2>&1); do
			if [ $? -eq 255 ]; then
				# bin/console is broken for a reason other than the database being unreachable;
				# retrying cannot help, so fail loudly instead of burning the whole timeout.
				break
			fi
			sleep 1
			ATTEMPTS_LEFT_TO_REACH_DATABASE=$((ATTEMPTS_LEFT_TO_REACH_DATABASE - 1))
			echo "Still waiting for database to be ready... $ATTEMPTS_LEFT_TO_REACH_DATABASE attempts left."
		done

		if [ $ATTEMPTS_LEFT_TO_REACH_DATABASE -eq 0 ]; then
			echo >&2 "The database is not up or not reachable:"
			echo >&2 "$DATABASE_ERROR"
			exit 1
		fi
		echo "The database is now ready and reachable."

		if [ "$( php bin/console doctrine:query:sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_name = 'doctrine_migration_versions'" --no-interaction 2>/dev/null | grep -c 1 )" -eq 0 ]; then
			php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
		fi
	fi

	setfacl -R -m u:www-data:rwX -m u:"$(whoami)":rwX var || true
	setfacl -dR -m u:www-data:rwX -m u:"$(whoami)":rwX var || true
fi

exec docker-php-entrypoint "$@"
