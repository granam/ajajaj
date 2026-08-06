<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Entity;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Exception\InvalidCurrency;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    #[Test]
    public function it_keeps_minor_units_exactly(): void
    {
        $price = new Money(47000, 'CZK');

        self::assertSame(47000, $price->amount);
        self::assertSame('CZK', $price->currency);
    }

    #[Test]
    public function it_compares_amount_and_currency_together(): void
    {
        $czech = new Money(47000, 'CZK');

        self::assertTrue($czech->equals(new Money(47000, 'CZK')));
        self::assertFalse($czech->equals(new Money(47000, 'EUR')));
        self::assertFalse($czech->equals(new Money(47001, 'CZK')));
    }

    /**
     * Rejecting these at construction is what keeps equals() a plain string comparison —
     * otherwise "czk" and "CZK" are two currencies that look like one.
     */
    #[Test]
    #[DataProvider('provideUnacceptableCurrencies')]
    public function it_rejects_anything_that_is_not_an_iso_4217_code(string $currency): void
    {
        $this->expectException(InvalidCurrency::class);

        new Money(1, $currency);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnacceptableCurrencies(): iterable
    {
        yield 'lower case' => ['czk'];
        yield 'mixed case' => ['Czk'];
        yield 'symbol' => ['Kč'];
        yield 'too short' => ['CZ'];
        yield 'too long' => ['CZKK'];
        yield 'empty' => [''];
    }
}
