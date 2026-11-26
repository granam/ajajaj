#!/usr/bin/env bash
# Fails when a committed migration would run no SQL.
#
# The other direction from check-missing-migrations: that one catches an entity change
# nobody wrote a migration for, this one catches a migration that changes nothing. Both
# are ways the migration history and the schema drift apart, and neither finds the other's
# failure.
#
# An empty migration is not harmless. `make create-migration` writes a file whose name has
# to be changed by hand, so one committed before it was filled in — or emptied later by a
# bad merge — records itself as executed and is then skipped forever, on every database.
# Nextras itself refuses to run one ("... is empty"), so the first deploy that reaches it
# fails; this check moves that failure to the pull request.
set -euo pipefail
IFS=$'\n\t'

cd "$(dirname "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)")"

php bin/list-empty-migrations.php migrations
