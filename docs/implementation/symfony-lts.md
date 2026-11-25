# Symfony version

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing the Symfony constraints.**

## Symfony: LTS only

**This project tracks Symfony LTS releases, currently 7.4** — bug fixes to November 2028, security
to November 2029. Do not upgrade to a non-LTS branch, and do not let a Flex recipe or a
`composer require` quietly pull one in: check `extra.symfony.require` after any dependency change.

The reason is the project's own timeline. This core is meant to be maintained for years and
eventually deployed by other people; `what-people-say.md` found that **upgrade burden is what kills
cores**, and that pain concentrates in the framework and extension layers. A branch that loses
support in a year buys features we do not need at a cost we would keep paying. Symfony 8.1 was the
initial install and was moved off deliberately.

### The `symfony/doctrine-bridge < 7.4.14` pin is gone, with its cause

It was a workaround for `DoctrineDbalCacheAdapterSchemaListener` calling
`GenerateSchemaEventArgs::setSchema()`, which `doctrine/orm` guards behind an API DBAL has not
released — every schema command threw before doing any work
([symfony/symfony#64617](https://github.com/symfony/symfony/pull/64617)). Those commands were
Doctrine Migrations' `diff`. Nextras generates a diff through `SchemaTool` directly and never
raises that event, so the constraint had nothing left to protect and the bridge tracks `7.4.*`
again. Verified on 7.4.16, not assumed.
