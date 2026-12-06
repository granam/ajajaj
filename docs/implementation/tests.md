# Tests and fixtures

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing the test bootstrap, `make ci` or fixture loading.**

## Tests and fixtures

```bash
make ci          # everything, from nothing — what to run before pushing
make test        # phpunit alone
make fixtures    # purge and reload the development catalogue
make migrate     # apply pending migrations
```

**`make ci` starts from zero on purpose**: `clean-cache` deletes `var/cache` and `build` outright,
then the image is rebuilt, the test database is dropped and re-migrated, and only then do the tests
run. A green run therefore means the code is good, not that some cached artefact still happens to
fit it.

It ends with `warm-prod-cache` and `check-api-docs`, which are **tests, not cleanup**. The suite
compiles the production container too (`ProductionContainerCompilesTest`), through a stand-in
kernel and with the test variables loaded. `warm-prod-cache` compiles the real kernel without
them, though with the development settings, not the server's. `APP_DEBUG=0` is passed explicitly
because the dev compose override sets `APP_DEBUG=1` in the container — without it the check warms a
*debug* prod container, which compiles a different service set and quietly stops testing what
actually deploys.

`check-api-docs` then generates the API docs from a fresh production container and throws the
document away ([errors.md](errors.md)). The tests already request `/openapi.json`, so a mistake in a
description of this repository fails there first; what this step adds is the production container.
The production image build runs the same script, over whatever a shop has installed.

The same shape as another Symfony project's `ci`, which also brackets the run with a cache wipe
and a prod warmup.

The stack is the usual Symfony one: **PHPUnit + Foundry factories + DAMA
DoctrineTestBundle**, with fixtures loaded through a console command.

**The schema is built once, in `tests/bootstrap.php`, not per test.** DAMA wraps every test in a
transaction and rolls it back, so each test still sees a clean database without paying for a rebuild.
Bootstrap runs **migrations**, not `schema:create` — a migration that only works against a freshly
generated schema is one that fails on deploy, and running them here is what catches that.
`ajajaj:migrations:reset` drops the schema and replays every migration onto it, so that is one command
rather than the drop-then-migrate pair Doctrine needed.

Fixtures live in `src/<Module>/DataFixtures/` and load via plain `doctrine:fixtures:load`.

**There is no wrapper command, and there must not be one.** Fixtures purge every table, so the guard
matters — but it belongs at the bundle, not in our code: `DoctrineFixturesBundle` is registered for
`dev` and `test` only in `config/bundles.php`, so the command **does not exist in prod at all**. A
wrapper that checks `APP_ENV` would be strictly weaker (a check that can be edited out) and would
also drag `doctrine.fixtures.loader` into the prod container, where the service is absent — which
breaks container compilation outright.

If a fixture ever needs to be reachable in another environment, change the bundle registration
deliberately rather than routing around it.

Factories (`tests/Factory/`) are for tests; fixtures are for a browsable dev catalogue. The fixture
data is deliberately shaped like the real shop — Czech names, CZK minor units, the shop's numeric
product codes — and **one product is half-translated on purpose**, so the locale-fallback path is
visible just by opening the API.
