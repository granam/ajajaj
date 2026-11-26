#!/usr/bin/env bash
# Fails when the entities describe a schema no migration builds.
#
# Runs inside the container. Resets the test database so the comparison is against a fully
# migrated schema rather than whatever the database happens to hold, then asks for a
# migration: an empty one means the migrations already cover every entity change.
set -euo pipefail
IFS=$'\n\t'

cd "$(dirname "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)")"

php bin/console --env=test ajajaj:migrations:reset --no-interaction
generated="$(php bin/console --env=test ajajaj:migrations:create structures 'ci-check' | tail -1)"

# The command prints the path it wrote; keep the file only long enough to read it.
trap 'rm -f "${generated}"' EXIT

if [ -s "${generated}" ]; then
    printf 'These entity changes are not covered by any migration:\n\n'
    cat "${generated}"
    printf '\nRun `make create-migration`, rename the generated file, and commit it.\n'
    exit 1
fi
