# Reproducible image builds

An image build must fail only for reasons to do with the commit being built. This document
records why that principle was adopted, what it cost to learn, and where it stops.

## What happened

`make ci` could not complete at any point during a working session. The Docker rebuild died
installing Xdebug:

```
### INSTALLING REMOTE MODULE xdebug ###
No releases available for package "pecl.php.net/xdebug"
install failed
The command '/bin/sh -c set -eux; install-php-extensions xdebug' returned a non-zero code: 1
```

Nothing in the repository was wrong. PECL was having an outage, and `install-php-extensions
xdebug` asks PECL what "xdebug" means at build time.

The cost was not the outage, which cleared on its own. It was that `make ci` is this project's
single guarantee — it deletes `var/cache` and `build`, rebuilds the image, drops and re-migrates
the test database, runs the suite, and finishes with a production cache warmup. With the rebuild
failing, roughly ten commits were verified by running PHPUnit and the prod `cache:warmup` against
the *existing* image. That covers the tests and container compilation. It does not cover the image
building at all, migrations applying to a freshly dropped database, or fixtures loading from
scratch.

So a third party's availability decided whether this project could verify its own work.

## The first answer, and why it was only half of one

[PR #14](https://github.com/granam/ajajaj/pull/14) added `WITH_XDEBUG`, defaulting to `1`, with CI
setting `0`. That removed CI's exposure entirely — CI no longer contacts PECL — and it was worth
doing for a second reason: the Xdebug layer sits after the source `COPY`, so it never caches and
cost ~22s of every run.

But it left the fragile path as the *default* path. A developer running `make build` still resolved
`xdebug` unpinned, and would still have hit the identical failure during the same outage. The
choice made was "make it skippable", not "make it reliable".

## Pinning a version does not fix this

This is the part that is easy to get wrong, and it was verified rather than assumed.

The obvious fix is `install-php-extensions xdebug-3.5.3`. It looks like it removes the question
PECL was failing to answer. It does not. Blackholing `pecl.php.net` inside the image and installing
the *pinned* version reproduces the original error exactly:

```
### INSTALLING REMOTE MODULE xdebug ###
  (installing version 3.5.3)
No releases available for package "pecl.php.net/xdebug"
install failed
```

Reading `install-php-extensions` explains it. A bare version skips `resolvePHPModuleVersion`, so
the `allreleases.xml` lookup never happens — but the install itself still runs `pecl install
xdebug-3.5.3`, and *that* downloads from pecl.php.net. A pin decides **which** version is wanted;
it does not change **where the bytes come from**.

The distinction matters beyond this one extension: pinning buys determinism, not availability.
They are different properties and only one of them was the problem here.

## What we do

**Fetch each PECL tarball ourselves, from PECL with the project's own release as a
fallback, and verify its checksum.** `frankenphp/install-pecl-extension.sh` does this for all
three, taking a name and a URL plus SHA-256 for each of the two sources:

```dockerfile
install-pecl-extension redis \
    https://pecl.php.net/get/redis-6.3.0.tgz \
    0d5141f634bd1db6c1ddcda053d25ecf2c4fc1c395430d534fd3f8d51dd7f0b5 \
    https://github.com/phpredis/phpredis/archive/refs/tags/6.3.0.tar.gz \
    cb8f81df1a275599e4f8ddcfec7e1f65ed1953e6f5673649149fd680ebff4cad \
    liblzf \
    https://github.com/nemequ/liblzf/archive/fb25820c…459a.tar.gz \
    8e425b5bf7a569543e29cb4a16a913445d80c4efe83b371760ca798ca9b819ed
```

The trailing three arguments are optional and specific to phpredis — see *A git tag is not a
release* below. `apcu` and Xdebug take five arguments and stop.

It curls the primary, falls back on failure, checks the hash of whichever it got, unpacks, and
hands `install-php-extensions` the absolute path of the unpacked directory — a form it accepts,
reading the package's own `package.xml` instead of asking a registry anything.

Three things make this honest rather than merely different:

- **Each source carries its own checksum.** PECL's release tarball and a GitHub tag archive are
  different bytes even at the same version, because GitHub repacks the tag. One shared hash would
  therefore be wrong for one of them; two hashes state exactly what each source is expected to be.
  Xdebug is the exception that shows the rule — `pecl.php.net` and `xdebug.org` serve
  byte-identical files (`f073de91…cb2d` from both), so its two hashes are the same, verified rather
  than assumed.
- **The checksum is what makes a fallback safe.** Downloading from whichever host answers means
  trusting whichever host answers. Verifying the bytes removes the need to.
- **The pin and the fallback do different jobs.** The version is what makes a checksum meaningful
  at all — you cannot pin a hash to a moving target. The fallback is what survives an outage.
  Neither alone is sufficient, which is precisely the finding above.

### A git tag is not a release

The fallback source is the interesting part, and it is where the naive version breaks. A GitHub tag
archive looks like the same code at the same version, and for `apcu` and Xdebug it is. For phpredis
it is not:

```
### INSTALLING REMOTE MODULE redis ###
  (installing version 6.3.0 from /tmp/…/phpredis-6.3.0)
ERROR: file /tmp/…/phpredis-6.3.0/liblzf/LICENSE does not exist
```

phpredis keeps `liblzf` as a **git submodule**. GitHub's tag archives do not expand submodules, so
`liblzf/` arrives as an empty directory, while PECL's tarball — assembled at release time — contains
the six files. `pear` validates the package against its own `package.xml`, which declares those
files, and refuses to build. Note this is not a compile failure: lzf compression defaults to `off`
and the sources are never compiled. It is a *packaging* check, so "the feature is disabled anyway"
does not save it.

The fix is to fetch the submodule at the commit phpredis pins (`fb25820c`, from `.gitmodules` plus
the tree entry) and unpack it into place, with its own checksum like everything else. It runs only
on the fallback path, because the primary tarball already has the files.

The general lesson is worth more than the fix: **a git tag and a release tarball are different
artefacts**, and substituting one for the other is only safe once you have checked what the release
process adds. Here it added vendored submodule sources. Elsewhere it might be generated configure
scripts or a version header.

Two smaller traps from the same mechanism:

- The two shapes disagree about where `package.xml` lives — a PECL tarball puts it one level *above*
  the source directory, a GitHub tag archive puts it inside. Handing `install-php-extensions` the
  wrong one fails with `Unable to find the package.xml file in the directory`.
- The tag archive is named after the **repository**, not the extension: `phpredis-6.3.0`, not
  `redis-6.3.0`. So the script locates the unpacked directory rather than deriving its name.

## Three extensions are exposed, not one

The instinct after this kind of outage is to fix the extension that failed. That would have been
wrong here, and the test caught it: with `pecl.php.net` blackholed, a build that had only fixed
Xdebug still died — on `apcu`, in the **production** stage, long before reaching the dev stage at
all. Xdebug was simply the first thing the original outage happened to hit.

| Extension | Source | Treatment |
|---|---|---|
| `apcu`, `redis` | PECL | pinned, checksummed, GitHub tag as fallback |
| `xdebug` (dev only) | PECL | pinned, checksummed, `xdebug.org` as fallback |
| `intl`, `opcache`, `pdo_pgsql`, `zip` | PHP source tree (`/usr/src/php/ext`) | none — tracks the base image |
| `@composer` | phar | version pinned |

The four bundled extensions are compiled from the PHP sources inside the base image and never
contact PECL. A version on them would pin nothing: they track whatever PHP the base image ships.
Writing one anyway would be worse than useless — it would imply a guarantee that does not exist,
and it would need updating on every PHP bump for no effect.

So the rule that decides the table is not "which extension broke" but **"which of these does a
build resolve from a remote registry"**. Only that question generalises.

## Where this stops

**The base image is not pinned by digest.** `dunglas/frankenphp:1-php8.4` is a moving tag, and a
rebuild can pick up a new one. That is a deliberate remaining hole, not an oversight: the tag
tracks security patches for PHP and FrankenPHP, and freezing it means taking responsibility for
noticing those by hand. The exposure is also different in kind — Docker Hub going down stops the
build, but it does not silently install different software, because the layers are content-addressed
and cached locally. `DOCKER_BUILDKIT=0` (see the `Makefile`) already means a cached base image is
reused rather than re-resolved.

**`apt-get install` is unpinned.** Four packages (`acl`, `file`, `gettext`, `git`) come from Debian
with no version. Debian's archive is considerably more reliable than PECL and pinning against a
rolling suite creates its own failure — a pinned version disappears from the index when the suite
moves, so the build breaks *because* it was pinned. Left alone deliberately.

**Composer dependencies are already pinned**, by `composer.lock`. That mechanism is not in question
here and needed no change.

**There is no lock file for this.** The version lives in the two URLs and the checksums beside them,
so an upgrade is: change the version in both URLs, re-download both, put the new hashes in, rebuild.
Deliberately manual — three extensions do not justify a tool, and a wrong hash fails the build
loudly rather than installing something unexpected. If this list grows past a handful, that
trade-off is worth revisiting.

## The general rule

Anything a build resolves from a remote registry at build time can fail for reasons unrelated to
the change being tested — the same class of problem as an unpinned dependency, and the reason
`composer.lock` exists.

Where that is cheap to remove, remove it: pin the version, and fetch from more than one host with
the bytes verified. Where removing it costs more than it saves — a rolling Debian suite, a base
image tag carrying security updates — leave it and say so, here, rather than leaving the next
reader to wonder whether it was considered.
