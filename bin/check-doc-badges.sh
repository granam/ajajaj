#!/usr/bin/env bash
# Fails on an `Added in vX.Y` badge that names no released minor of this branch's major.
# Runs on the host, not in the app container: it needs the repository's tags.
set -euo pipefail
IFS=$'\n\t'

cd "$(dirname "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)")"

released=$(git tag --merged HEAD --list 'v[0-9]*.[0-9]*.0' | sed -E 's/^v([0-9]+)\.([0-9]+)\.0$/\1.\2/' | sort -t. -k1,1n -k2,2n)
major=$(printf '%s\n' "$released" | tail -n 1 | cut -d. -f1)

failures=0

while IFS=: read -r file line badge; do
    version=${badge#Added in v}
    reason=''

    if [[ $version == *.0 ]]; then
        reason='a major needs no badge: absence already means "since day one of this major"'
    elif [[ -z $major ]]; then
        reason='this branch has no release yet'
    elif [[ ${version%%.*} != "$major" ]]; then
        reason="this branch is major $major"
    elif ! grep -qxF "$version" <<< "$released"; then
        reason="no tag v$version.0 is merged into this branch"
    fi

    if [[ -n $reason ]]; then
        echo "$file:$line: \"$badge\": $reason" >&2
        failures=$((failures + 1))
    fi
done < <(grep -rnoE 'Added in v[0-9]+\.[0-9]+' documentation README.md || true)

exit $((failures > 0))
