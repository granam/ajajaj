<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Pipeline;

use Ajajaj\Authorization\Permission\Permission;
use Ajajaj\Authorization\Viewer\Viewer;
use Ajajaj\Catalogue\Projection\ProjectedField;
use Ajajaj\Catalogue\Projection\ProjectionCoordinates;
use Ajajaj\Catalogue\Source\CountMode;
use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Catalogue\Source\Range;
use Ajajaj\Catalogue\Source\ResolvedFilter;
use Ajajaj\Catalogue\Source\SortDirection;
use Ajajaj\Pipeline\PipelineCacheKey;
use Ajajaj\Pipeline\PipelineContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The contract a response cache must honour, pinned before any cache exists.
 *
 * Two halves, and they fail in opposite directions. **Two requests that differ must not share
 * a key** — that one is a data leak, and the viewer case is the reason this class was written.
 * **Two requests that are the same must share one** — that one is only a hit rate, but a key
 * that varied with the order a client happened to name its filters would cache nothing while
 * looking like it worked.
 */
final class PipelineCacheKeyTest extends TestCase
{
    #[Test]
    public function two_viewers_do_not_share_a_key(): void
    {
        $anonymous = self::keyFor(Viewer::anonymous());
        $administrator = self::keyFor(self::viewerHolding('catalogue.product:write'));

        self::assertNotSame($anonymous, $administrator);
    }

    /**
     * The failure this whole class exists to prevent, stated as its own test: a response
     * computed for someone entitled to more must never be served to someone entitled to less,
     * even when both are logged in and asking the identical question.
     */
    #[Test]
    public function two_accounts_with_different_permissions_do_not_share_a_key(): void
    {
        $identity = Uuid::v7();

        $reader = self::keyFor(Viewer::authenticated($identity, [Permission::fromName('catalogue.product:read')]));
        $writer = self::keyFor(Viewer::authenticated($identity, [Permission::fromName('catalogue.product:write')]));

        self::assertNotSame(
            $reader,
            $writer,
            'the same account holding different permissions may see different catalogues',
        );
    }

    #[Test]
    public function two_accounts_with_different_scopes_do_not_share_a_key(): void
    {
        $identity = Uuid::v7();
        $permissions = [Permission::fromName('catalogue.product:write')];

        self::assertNotSame(
            self::keyFor(Viewer::authenticated($identity, $permissions, ['cz'])),
            self::keyFor(Viewer::authenticated($identity, $permissions, ['pl'])),
        );
    }

    #[Test]
    public function every_anonymous_request_shares_one_key(): void
    {
        // The property that makes "anonymous is a value, not an absence" cost nothing: the
        // common case does not fragment the cache.
        self::assertSame(self::keyFor(Viewer::anonymous()), self::keyFor(Viewer::anonymous()));
    }

    #[Test]
    public function the_same_request_from_the_same_viewer_gives_one_key(): void
    {
        $viewer = self::viewerHolding('catalogue.product:write');

        self::assertSame(self::keyFor($viewer), self::keyFor($viewer));
    }

    #[Test]
    public function locale_and_currency_each_vary_the_key(): void
    {
        $base = self::keyFor(Viewer::anonymous());

        self::assertNotSame($base, self::keyFor(Viewer::anonymous(), locale: 'pl'));
        self::assertNotSame($base, self::keyFor(Viewer::anonymous(), currency: 'EUR'));
    }

    #[Test]
    public function paging_and_counting_vary_the_key(): void
    {
        self::assertNotSame(
            PipelineCacheKey::forContext(self::context(new Criteria(limit: 30))),
            PipelineCacheKey::forContext(self::context(new Criteria(limit: 60))),
        );

        self::assertNotSame(
            PipelineCacheKey::forContext(self::context(new Criteria(after: null))),
            PipelineCacheKey::forContext(self::context(new Criteria(after: 'cursor'))),
        );

        self::assertNotSame(
            PipelineCacheKey::forContext(self::context(new Criteria(countMode: CountMode::None))),
            PipelineCacheKey::forContext(self::context(new Criteria(countMode: CountMode::Exact))),
        );
    }

    /**
     * A client naming its filters in another order is asking the same question. Without this
     * the key would vary with an order no one controls, and the cache would miss almost
     * always while appearing to work.
     */
    #[Test]
    public function the_order_filters_are_named_in_does_not_vary_the_key(): void
    {
        $first = new Criteria();
        $first->filterBy('code', '1560');
        $first->filterBy('brand', 'acme');

        $second = new Criteria();
        $second->filterBy('brand', 'acme');
        $second->filterBy('code', '1560');

        self::assertSame(
            PipelineCacheKey::forContext(self::context($first)),
            PipelineCacheKey::forContext(self::context($second)),
        );
    }

    /**
     * Sort order is the answer's order, so unlike filters it must not be normalised: two
     * different orderings are two different responses.
     */
    #[Test]
    public function the_order_of_sorting_does_vary_the_key(): void
    {
        $first = new Criteria();
        $first->sortBy('code');
        $first->sortBy('createdAt');

        $second = new Criteria();
        $second->sortBy('createdAt');
        $second->sortBy('code');

        self::assertNotSame(
            PipelineCacheKey::forContext(self::context($first)),
            PipelineCacheKey::forContext(self::context($second)),
        );
    }

    #[Test]
    public function sort_direction_varies_the_key(): void
    {
        $ascending = new Criteria();
        $ascending->sortBy('code', SortDirection::Ascending);

        $descending = new Criteria();
        $descending->sortBy('code', SortDirection::Descending);

        self::assertNotSame(
            PipelineCacheKey::forContext(self::context($ascending)),
            PipelineCacheKey::forContext(self::context($descending)),
        );
    }

    #[Test]
    public function a_resolved_range_varies_the_key_by_both_bounds(): void
    {
        self::assertNotSame(
            PipelineCacheKey::forContext(self::context(self::priced(Range::between(100, 500)))),
            PipelineCacheKey::forContext(self::context(self::priced(Range::between(100, 900)))),
        );

        // An open-ended range and a bounded one are different questions, and an empty string
        // for the missing bound must not make "under 500" look like "500 to nothing".
        self::assertNotSame(
            PipelineCacheKey::forContext(self::context(self::priced(Range::between(null, 500)))),
            PipelineCacheKey::forContext(self::context(self::priced(Range::between(500, null)))),
        );
    }

    /**
     * A multi-select facet is a set, so ticking two boxes in either order is one question —
     * the mirror of the sorting case, and the reason each is handled explicitly rather than
     * both being normalised or neither.
     */
    #[Test]
    public function the_order_of_a_multi_select_facet_does_not_vary_the_key(): void
    {
        $first = new Criteria();
        $first->filterByResolved(ResolvedFilter::anyOf(
            ProjectedField::Availability,
            ProjectionCoordinates::none(),
            ['in_stock', 'on_backorder'],
        ));

        $second = new Criteria();
        $second->filterByResolved(ResolvedFilter::anyOf(
            ProjectedField::Availability,
            ProjectionCoordinates::none(),
            ['on_backorder', 'in_stock'],
        ));

        self::assertSame(
            PipelineCacheKey::forContext(self::context($first)),
            PipelineCacheKey::forContext(self::context($second)),
        );
    }

    #[Test]
    public function a_resolved_filter_varies_the_key_by_its_coordinates(): void
    {
        $czech = new Criteria();
        $czech->filterByResolved(ResolvedFilter::inRange(
            ProjectedField::PriceGross,
            ProjectionCoordinates::forCurrency('CZK'),
            Range::between(100, 500),
        ));

        $euro = new Criteria();
        $euro->filterByResolved(ResolvedFilter::inRange(
            ProjectedField::PriceGross,
            ProjectionCoordinates::forCurrency('EUR'),
            Range::between(100, 500),
        ));

        // The same numbers mean different things per currency, so a key that ignored the
        // coordinate would answer a Czech price band with a euro one's result set.
        self::assertNotSame(
            PipelineCacheKey::forContext(self::context($czech)),
            PipelineCacheKey::forContext(self::context($euro)),
        );
    }

    /**
     * Components are length-prefixed rather than joined by a separator, so no value can be
     * chosen to make two different requests collide. Without that, a filter value containing
     * whatever the separator happened to be would let one page of the catalogue answer for
     * another — and today's values cannot contain one, which is exactly why it would go
     * unnoticed until they could.
     */
    #[Test]
    public function a_filter_value_cannot_be_crafted_to_collide_with_another_request(): void
    {
        $one = new Criteria();
        $one->filterBy('brand', 'a');
        $one->filterBy('code', 'b');

        // The value reproduces the separators *and* the literal markers a naive join emits
        // between components, which is what a forgery actually has to do. A value that merely
        // contains a colon collides with nothing, so testing that would prove the encoding
        // safe when it was not.
        $crafted = new Criteria();
        $crafted->filterBy('brand', 'a:filter:code:string:b');

        self::assertNotSame(
            PipelineCacheKey::forContext(self::context($one)),
            PipelineCacheKey::forContext(self::context($crafted)),
        );
    }

    /**
     * PHP's default sort compares numeric-looking strings *numerically*, so `"1e2"` and
     * `"100"` compare equal and keep their input order — one facet selection then produces two
     * keys, defeating the normalisation the sort exists for. Availability's values are
     * non-numeric, which is exactly why this survived the first version of these tests; a
     * brand, size or SKU facet is where it would bite.
     */
    #[Test]
    public function a_multi_select_facet_of_numeric_looking_values_still_gives_one_key(): void
    {
        $first = new Criteria();
        $first->filterByResolved(ResolvedFilter::anyOf(
            ProjectedField::Availability,
            ProjectionCoordinates::none(),
            ['1e2', '100'],
        ));

        $second = new Criteria();
        $second->filterByResolved(ResolvedFilter::anyOf(
            ProjectedField::Availability,
            ProjectionCoordinates::none(),
            ['100', '1e2'],
        ));

        self::assertSame(
            PipelineCacheKey::forContext(self::context($first)),
            PipelineCacheKey::forContext(self::context($second)),
        );
    }

    /**
     * The same instability one level up, and reachable because a field name is client-supplied
     * — PHP has already coerced a numeric one to an int array key by the time it is sorted.
     */
    #[Test]
    public function filters_with_numeric_looking_names_still_give_one_key(): void
    {
        $first = new Criteria();
        $first->filterBy('1e2', 'a');
        $first->filterBy('100', 'b');

        $second = new Criteria();
        $second->filterBy('100', 'b');
        $second->filterBy('1e2', 'a');

        self::assertSame(
            PipelineCacheKey::forContext(self::context($first)),
            PipelineCacheKey::forContext(self::context($second)),
        );
    }

    /**
     * Resolved filters are a list because a field may be constrained twice, not because their
     * order means anything — and the order is set by hooks appending to the criteria, which is
     * a graph the client does not control. Two hooks running in either order ask one question.
     */
    #[Test]
    public function the_order_resolved_filters_were_added_in_does_not_vary_the_key(): void
    {
        $availability = ResolvedFilter::anyOf(
            ProjectedField::Availability,
            ProjectionCoordinates::none(),
            ['in_stock'],
        );
        $price = ResolvedFilter::inRange(
            ProjectedField::PriceGross,
            ProjectionCoordinates::forCurrency('CZK'),
            Range::between(100, 500),
        );

        $first = new Criteria();
        $first->filterByResolved($availability);
        $first->filterByResolved($price);

        $second = new Criteria();
        $second->filterByResolved($price);
        $second->filterByResolved($availability);

        self::assertSame(
            PipelineCacheKey::forContext(self::context($first)),
            PipelineCacheKey::forContext(self::context($second)),
        );
    }

    /**
     * A second bound on the locale, for a context nothing negotiated: a request now arrives
     * having been matched against the served locales, but an import or a plugin can build a
     * context by hand — and without a bound one response becomes N cache entries, evicting
     * the real ones and never hitting.
     */
    #[Test]
    public function an_unrecognisable_locale_cannot_multiply_cache_entries(): void
    {
        $junk = self::keyFor(Viewer::anonymous(), locale: \str_repeat('a', 200));
        $otherJunk = self::keyFor(Viewer::anonymous(), locale: 'not a language tag at all');

        self::assertSame($junk, $otherJunk, 'unrecognisable locales must share one bucket');

        // And a real locale is still distinguished, so the bound costs nothing legitimate.
        self::assertNotSame($junk, self::keyFor(Viewer::anonymous(), locale: 'cs'));
        self::assertNotSame(
            self::keyFor(Viewer::anonymous(), locale: 'cs'),
            self::keyFor(Viewer::anonymous(), locale: 'de_AT'),
        );
    }

    /**
     * The hyphen is the spelling a locale actually arrives in — it is how the table stores
     * a regional locale and how RequestedLocale hands one over. Accepting only Symfony's
     * underscored form would pool every served regional locale into the junk bucket, so one
     * Austrian response would be served to a German one and to anything unparseable.
     */
    #[Test]
    public function a_regional_locale_is_distinguished_from_its_base_and_from_junk(): void
    {
        $junk = self::keyFor(Viewer::anonymous(), locale: 'not a language tag at all');

        $austrian = self::keyFor(Viewer::anonymous(), locale: 'de-AT');

        self::assertNotSame($junk, $austrian);
        self::assertNotSame(self::keyFor(Viewer::anonymous(), locale: 'de'), $austrian);
    }

    /**
     * Accepting two spellings without folding them is how one response becomes N entries —
     * the multiplication this shaping exists to bound, caused by the shaping itself. The
     * separator is Symfony's internal detail and case is insignificant per RFC 5646
     * §2.1.1, so all three spellings are one request and must be one key.
     */
    #[Test]
    public function one_locale_spelled_several_ways_is_one_key(): void
    {
        $hyphenated = self::keyFor(Viewer::anonymous(), locale: 'de-AT');

        self::assertSame($hyphenated, self::keyFor(Viewer::anonymous(), locale: 'de_AT'));
        self::assertSame($hyphenated, self::keyFor(Viewer::anonymous(), locale: 'DE-at'));
    }

    /**
     * `true` and `'1'` are different filters that a plain string cast makes identical.
     */
    #[Test]
    public function a_filter_value_does_not_lose_its_type(): void
    {
        $boolean = new Criteria();
        $boolean->filterBy('available', true);

        $string = new Criteria();
        $string->filterBy('available', '1');

        self::assertNotSame(
            PipelineCacheKey::forContext(self::context($boolean)),
            PipelineCacheKey::forContext(self::context($string)),
        );
    }

    /**
     * Scopes are a set built from an unordered query result, so the order they arrive in must
     * not change the key — it was not sorted at all, so one viewer had two keys depending on
     * how the database felt.
     */
    #[Test]
    public function the_order_of_a_viewers_scopes_does_not_vary_the_key(): void
    {
        $identity = Uuid::v7();
        $permissions = [Permission::fromName('catalogue.product:write')];

        self::assertSame(
            self::keyFor(Viewer::authenticated($identity, $permissions, ['cz', 'pl'])),
            self::keyFor(Viewer::authenticated($identity, $permissions, ['pl', 'cz'])),
        );
    }

    private static function priced(Range $range): Criteria
    {
        $criteria = new Criteria();
        $criteria->filterByResolved(ResolvedFilter::inRange(
            ProjectedField::PriceGross,
            ProjectionCoordinates::forCurrency('CZK'),
            $range,
        ));

        return $criteria;
    }

    private static function viewerHolding(string $permission): Viewer
    {
        return Viewer::authenticated(Uuid::v7(), [Permission::fromName($permission)]);
    }

    private static function keyFor(Viewer $viewer, string $locale = 'cs', string $currency = 'CZK'): string
    {
        return PipelineCacheKey::forContext(
            new PipelineContext(new Criteria(), $locale, $currency, $viewer),
        );
    }

    private static function context(Criteria $criteria): PipelineContext
    {
        return new PipelineContext($criteria, 'cs', 'CZK', Viewer::anonymous());
    }
}
