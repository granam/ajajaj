#!/usr/bin/env bash
# Fails when the API docs cannot be generated: some bad problem descriptions compile into the
# container and show only then. `make check-api-docs` and the production image build run it.
set -euo pipefail
IFS=$'\n\t'

cd "$(dirname "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)")"

# A document that cannot be encoded as JSON is printed empty, with exit code 0.
if ! php bin/console api:openapi:export | grep '"openapi":' > /dev/null; then
    echo 'The API docs were not generated. With no error above, the likely cause is a value' \
        'that cannot be encoded as JSON, such as invalid UTF-8 in a description.' >&2
    exit 1
fi
