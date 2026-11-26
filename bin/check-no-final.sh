#!/usr/bin/env bash
# Fails on `final` in the project's own PHP. A rule that was only written down, in
# CLAUDE.md, did not keep it out.
set -euo pipefail
IFS=$'\n\t'

cd "$(dirname "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)")"

php bin/list-final-declarations.php bin config migrations public src tests ./*.php
