#!/usr/bin/env bash
# Fails when the API docs cannot be generated: some bad problem descriptions compile into the
# container and show only then. `make check-api-docs` and the production image build run it.
set -euo pipefail
IFS=$'\n\t'

cd "$(dirname "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)")"

document=$(php bin/console api:openapi:export)

# A document that cannot be encoded as JSON is printed empty, with exit code 0.
if [[ $document != *'"openapi":'* ]]; then
    echo 'The API docs came out empty. The document could not be encoded as JSON, for example' \
        'because of invalid UTF-8 in a description.' >&2
    exit 1
fi
