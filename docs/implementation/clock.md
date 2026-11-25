# The clock

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing anything that reads or compares time.**

## One clock, and the instant travels

**Every instant originates from `Psr\Clock\ClockInterface`.** Never `new DateTimeImmutable()`,
`time()`, `date()`, `NOW()`, `CURRENT_TIMESTAMP` or a driver's `now()` helper. `symfony/clock`
provides the implementation and `MockClock`; the interface is autowired.

**A query receives the instant as a bound parameter, never as SQL.** This is the part that is
easy to get wrong, because the surveyed cores all do it the other way — Medusa emits
`knex.fn.now()`, Spree compares against `Time.current` inside a scope. Evaluating a validity
window *at read time* is right (see [filtering.md](filtering.md)); letting the **database** decide
*which instant* is not:

```php
$now = $this->clock->now();
$queryBuilder
    ->andWhere('pricing.startsAt IS NULL OR pricing.startsAt <= :now')
    ->setParameter('now', $now);
```

Three reasons, in increasing weight. A `MockClock` cannot reach into the database, so a test
that freezes time cannot assert anything about `NOW()`. `PriceContext` already carries an `at`
member for a preview of tomorrow's promotion or a backdated invoice — `NOW()` silently
overrides it, making that member a lie. And under worker mode with several FrankenPHP
containers, two queries in one request can observe two different `NOW()` values from two
database sessions; the instant has to be decided once, in PHP, and carried.

**Entities take their creation time as a required constructor argument.** An entity is not
DI-managed and cannot hold the clock — but it does not need to, because an instant is a value
and passing a value couples nothing. Required rather than defaulted, since a nullable default
means a forgotten argument silently falls back to wall-clock time and the seam applies only
where someone remembered it. `ProductFactory` is where the clock enters the catalogue.

The payoff is that `createdAt` becomes assertable. It is a published sort field, and ordering
by it cannot be tested at all when every row is stamped with whenever the suite happened to
run. Tests use `Ajajaj\Tests\FixedClock` for a stable instant, or `MockClock` when they need
to move time.
