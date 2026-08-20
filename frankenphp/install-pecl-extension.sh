#!/bin/sh
# `install-php-extensions redis` asks PECL what "redis" means at build time, so a PECL
# outage stops every rebuild of this project — which is exactly what happened, blocking
# `make ci` for a working session while roughly ten commits went verified without an
# image build at all.
#
# Pinning the version does not fix that on its own. `install-php-extensions redis-6.3.0`
# skips the version *lookup* but still runs `pecl install`, which downloads from
# pecl.php.net and fails with the same "No releases available" error. Verified by
# blackholing the host, not assumed. So the fallback source is the part that keeps a
# build working, and the pin is what makes the downloaded bytes checkable.
#
# Usage:
#   install-pecl-extension <name> <primary-url> <primary-sha256> \
#                          <fallback-url> <fallback-sha256> \
#                          [<vendor-subdir> <vendor-url> <vendor-sha256>]
#
# The two sources are separate artefacts — PECL's assembled release tarball and the
# project's own git tag — so each carries its own checksum rather than one shared hash.
#
# The optional vendor triple exists because a git tag is not always a complete release.
# phpredis keeps liblzf as a git submodule, and a GitHub tag archive contains an *empty*
# liblzf/ directory; pear then rejects the package because package.xml declares files
# that do not exist ("ERROR: file .../liblzf/LICENSE does not exist"). Supplying the
# submodule's own pinned tarball fills it in. PECL's tarball already has these files, so
# the vendor fetch only happens on the fallback path.

set -eu

name="$1"
primary_url="$2"
primary_sha256="$3"
fallback_url="$4"
fallback_sha256="$5"
vendor_subdir="${6:-}"
vendor_url="${7:-}"
vendor_sha256="${8:-}"

work="$(mktemp -d)"
tarball="$work/$name.tgz"
used_fallback=0

if curl -sSLf -o "$tarball" "$primary_url"; then
	expected="$primary_sha256"
else
	echo "Primary source unavailable, falling back to $fallback_url" >&2
	curl -sSLf -o "$tarball" "$fallback_url"
	expected="$fallback_sha256"
	used_fallback=1
fi

echo "$expected  $tarball" | sha256sum -c -

tar -xzf "$tarball" -C "$work"

# install-php-extensions accepts an absolute directory and reads the package.xml inside
# it, which is how a locally-fetched tarball gets installed without contacting a
# registry. The two source shapes disagree about where that file sits: a PECL tarball
# puts it one level *above* the sources, a GitHub tag archive puts it inside. Locate the
# source directory rather than deriving it from $name — the tag archive is named after
# the repository, which is not always the extension ("phpredis" versus "redis").
source_dir="$(find "$work" -mindepth 1 -maxdepth 1 -type d)"
if [ ! -d "$source_dir" ]; then
	echo "Expected exactly one source directory in $work, found: $source_dir" >&2
	exit 1
fi
if [ ! -f "$source_dir/package.xml" ]; then
	cp "$work/package.xml" "$source_dir/package.xml"
fi

if [ "$used_fallback" = "1" ] && [ -n "$vendor_subdir" ]; then
	vendor_tarball="$work/vendor.tgz"
	curl -sSLf -o "$vendor_tarball" "$vendor_url"
	echo "$vendor_sha256  $vendor_tarball" | sha256sum -c -
	# --strip-components=1 drops the archive's own top-level directory, so the files
	# land directly in the submodule path where package.xml expects them.
	tar -xzf "$vendor_tarball" -C "$source_dir/$vendor_subdir" --strip-components=1
fi

install-php-extensions "$source_dir"

rm -rf "$work"
