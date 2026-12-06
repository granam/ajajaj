<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Api\QueryParameter;

use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Api\QueryParameter\QueryParameterRegistry;
use Ajajaj\Catalogue\Api\QueryParameter\CatalogueQueryParameters;
use Ajajaj\Catalogue\Api\QueryParameter\Exceptions\QueryParameterRepeated;
use Ajajaj\Catalogue\Api\QueryParameter\RawQueryParsingLosses;
use Ajajaj\Catalogue\Api\QueryParameter\RegistryParameterShapes;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class RawQueryParsingLossesTest extends TestCase
{
    /**
     * The parsed query holds one well-formed `limit`, which is all PHP leaves of a repeat: only
     * the raw query string still shows the first value.
     */
    #[Test]
    public function it_reads_the_raw_query_string_rather_than_the_parsed_query(): void
    {
        $request = new Request(query: ['limit' => '1'], server: ['QUERY_STRING' => 'limit=5&limit=1']);

        $problems = $this->losses()->refuseInputLostInParsing($request, OperationName::ProductCollection);

        self::assertCount(1, $problems);
        self::assertInstanceOf(QueryParameterRepeated::class, $problems[0]);
    }

    /**
     * Switched off, as it is by default in production, a repeat is answered as PHP left it.
     */
    #[Test]
    public function nothing_is_refused_while_the_check_is_switched_off(): void
    {
        $request = new Request(query: ['limit' => '1'], server: ['QUERY_STRING' => 'limit=5&limit=1']);

        $problems = $this->losses(refuseLosses: false)->refuseInputLostInParsing($request, OperationName::ProductCollection);

        self::assertSame([], $problems);
    }

    #[Test]
    public function a_parsed_query_with_no_raw_query_string_has_lost_nothing_it_can_name(): void
    {
        $request = new Request(query: ['limit' => '1']);

        self::assertSame([], $this->losses()->refuseInputLostInParsing($request, OperationName::ProductCollection));
    }

    /**
     * A duplicated request keeps its parent's `QUERY_STRING` beside a query of its own, and
     * comparing the two would refuse input nobody sent.
     */
    #[Test]
    public function a_query_that_did_not_come_from_the_raw_query_string_is_not_judged_by_it(): void
    {
        $parent = new Request(
            query: ['availability' => ['in_stock', 'on_backorder']],
            server: ['QUERY_STRING' => 'availability[]=in_stock&availability[]=on_backorder'],
        );

        self::assertSame(
            [],
            $this->losses()->refuseInputLostInParsing(
                $parent->duplicate(['limit' => '1']),
                OperationName::ProductCollection,
            ),
        );
    }

    /**
     * PHP reads only the first `max_input_vars` pairs, and a repeat among them is still a repeat.
     */
    #[Test]
    public function a_repeat_is_refused_in_a_query_longer_than_php_reads(): void
    {
        $readable = (int) \ini_get('max_input_vars');
        $pairs = \array_merge(['limit=5', 'limit=1'], \array_fill(0, $readable, 'availability[]=in_stock'));

        \parse_str(\implode('&', \array_slice($pairs, 0, $readable)), $query);

        $problems = $this->losses()->refuseInputLostInParsing(
            new Request(query: $query, server: ['QUERY_STRING' => \implode('&', $pairs)]),
            OperationName::ProductCollection,
        );

        self::assertCount(1, $problems);
        self::assertInstanceOf(QueryParameterRepeated::class, $problems[0]);
    }

    /**
     * With `display_errors` off, as in production, PHP warns about each key nested too deep, and
     * this check adds no warning of its own.
     */
    #[Test]
    public function a_key_nested_too_deep_raises_no_warning_with_display_errors_off(): void
    {
        $query = 'limit' . \str_repeat('[]', 65) . '=1';
        $displayErrors = \ini_set('display_errors', '0');

        try {
            $problems = $this->losses()->refuseInputLostInParsing(
                new Request(server: ['QUERY_STRING' => $query]),
                OperationName::ProductCollection,
            );
        } finally {
            \ini_set('display_errors', (string) $displayErrors);
        }

        self::assertCount(1, $problems);
    }

    private function losses(bool $refuseLosses = true): RawQueryParsingLosses
    {
        $registry = new QueryParameterRegistry([new CatalogueQueryParameters()]);

        return new RawQueryParsingLosses($registry, new RegistryParameterShapes($registry), $refuseLosses);
    }
}
