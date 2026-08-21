<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Projection;

use Ajajaj\Catalogue\Projection\ProjectionCoordinates;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ProjectionCoordinatesTest extends TestCase
{
    /**
     * The canonical form is the storage key, so two coordinate sets naming the same
     * dimensions must produce it identically however they were built. Without the sort, a
     * projector writing them in one order and a filter asking in another would be two rows
     * for one value — and the filter would find nothing while the projection looked full.
     */
    #[Test]
    public function dimension_order_does_not_change_the_key(): void
    {
        $oneWay = new ProjectionCoordinates(['currency' => 'CZK', 'customerGroup' => 'b2b']);
        $theOther = new ProjectionCoordinates(['customerGroup' => 'b2b', 'currency' => 'CZK']);

        self::assertSame($oneWay->canonical(), $theOther->canonical());
        self::assertTrue($oneWay->equals($theOther));
    }

    /**
     * The empty coordinate has a key too, rather than being null. Availability is projected
     * at it today, and a null would make "varies with nothing" a different kind of thing
     * from "varies with currency" everywhere it is stored or compared.
     */
    #[Test]
    public function the_empty_coordinate_is_an_empty_string(): void
    {
        self::assertSame('', ProjectionCoordinates::none()->canonical());
    }

    #[Test]
    public function a_currency_coordinate_names_its_dimension(): void
    {
        self::assertSame('currency=CZK', ProjectionCoordinates::forCurrency('CZK')->canonical());
    }

    /**
     * A value containing a separator must not be able to impersonate another coordinate.
     *
     * Unescaped, `['a' => 'x&b=y']` and `['a' => 'x', 'b' => 'y']` both serialise to
     * `a=x&b=y` — so two genuinely different coordinates share one projection row and each
     * silently answers for the other. Latent today, because a currency code cannot contain a
     * separator; live the moment a dimension's value can.
     */
    #[Test]
    public function a_value_containing_a_separator_does_not_collide(): void
    {
        $oneDimension = new ProjectionCoordinates(['a' => 'x&b=y']);
        $twoDimensions = new ProjectionCoordinates(['a' => 'x', 'b' => 'y']);

        self::assertNotSame($oneDimension->canonical(), $twoDimensions->canonical());
        self::assertFalse($oneDimension->equals($twoDimensions));
    }

    /**
     * The same collision from the other side: punctuation in a dimension *name*.
     */
    #[Test]
    public function a_name_containing_a_separator_does_not_collide(): void
    {
        self::assertFalse(
            new ProjectionCoordinates(['a' => 'b=c'])
                ->equals(new ProjectionCoordinates(['a=b' => 'c'])),
        );
    }

    /**
     * The canonical form is the primary key's third column, so a key too long for it is
     * refused where the offending dimension can still be named — rather than surfacing as a
     * driver error inside somebody's flush. Truncating instead would reintroduce exactly the
     * collision the escaping above prevents.
     */
    #[Test]
    public function an_over_long_key_is_refused_rather_than_truncated(): void
    {
        $this->expectException(\LengthException::class);

        new ProjectionCoordinates(['group' => \str_repeat('x', 300)])->canonical();
    }

    /**
     * Different dimensions are different coordinates even when their values match — the
     * property that stops a customer-group price being read as a currency price once both
     * dimensions exist.
     */
    #[Test]
    public function different_dimensions_are_different_coordinates(): void
    {
        self::assertFalse(
            new ProjectionCoordinates(['currency' => 'CZK'])
                ->equals(new ProjectionCoordinates(['customerGroup' => 'CZK'])),
        );
    }
}
