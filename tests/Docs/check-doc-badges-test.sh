#!/usr/bin/env bash
# Runs bin/check-doc-badges.sh against throwaway repositories, one per kind of badge it must judge.
set -uo pipefail
IFS=$'\n\t'

checker="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)/bin/check-doc-badges.sh"
repository=$(mktemp -d)
trap 'rm -rf "$repository"' EXIT

git() { command git -C "$repository" -c user.email=test@example.com -c user.name=test -c tag.gpgsign=false -c commit.gpgsign=false "$@"; }

mkdir -p "$repository/bin" "$repository/documentation"
cp "$checker" "$repository/bin/"
echo '# Readme' > "$repository/README.md"
echo 'Page' > "$repository/documentation/page.md"
git init -q
git add -A
git commit -qm initial

failures=0

expect() {
    local expected=$1 case=$2 page=$3
    printf '%s\n' "$page" > "$repository/documentation/page.md"
    "$repository/bin/check-doc-badges.sh" 2> /dev/null
    local actual=$?

    if [[ $actual != "$expected" ]]; then
        echo "check-doc-badges: $case: exit $actual, expected $expected" >&2
        failures=$((failures + 1))
    fi
}

expect 0 'a page with no badge, before any release' 'Plain page'
expect 1 'a badge before any release' 'Added in v2.1'

git tag -a -m v2.0.0 v2.0.0
git tag -a -m v2.1.0 v2.1.0

expect 0 'a released minor' 'Added in v2.1'
expect 1 'a badge on a major' 'Added in v2.0'
expect 1 'a minor not released yet' 'Added in v2.4'
expect 1 'another major' 'Added in v1.3'

git tag -a -m v2.3.0-rc.0 v2.3.0-rc.0

expect 1 'a pre-release is not a release' 'Added in v2.3'
expect 0 'a pre-release does not confuse the major' 'Added in v2.1'

git switch -qc elsewhere
git commit -q --allow-empty -m elsewhere
git tag -a -m v2.2.0 v2.2.0
git switch -q -

expect 1 'a tag not merged into this branch' 'Added in v2.2'

mv "$repository/documentation" "$repository/renamed"

unreadable=$(LC_ALL=C "$repository/bin/check-doc-badges.sh" 2>&1)

if [[ $? == 0 || $unreadable != *'documentation: No such file'* ]]; then
    echo 'check-doc-badges: a folder it cannot read: not refused for that reason' >&2
    failures=$((failures + 1))
fi

exit $((failures > 0))
