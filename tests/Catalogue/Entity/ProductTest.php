<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Entity;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Exception\ProductWithoutVariant;
use Ajajaj\Tests\FixedClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ProductTest extends TestCase
{
    #[Test]
    public function it_always_has_a_variant_so_a_price_can_never_be_missing(): void
    {
        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());

        self::assertCount(1, $product->getVariants());
        self::assertSame(47000, $product->getDefaultVariant()->getPrice()->amount);
    }

    #[Test]
    public function its_default_variant_carries_the_product_code_as_sku(): void
    {
        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());

        self::assertSame('1560', $product->getDefaultVariant()->getSku());
    }

    #[Test]
    public function it_complains_loudly_when_its_last_variant_is_removed(): void
    {
        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $product->getVariants()->clear();

        $this->expectException(ProductWithoutVariant::class);

        $product->getDefaultVariant();
    }

    #[Test]
    public function it_stores_a_translation_per_locale(): void
    {
        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());

        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Popis.');
        $product->translate('pl', 'Krem kolagenowy', 'krem-kolagenowy');

        $czech = $product->getTranslation('cs');
        $polish = $product->getTranslation('pl');

        self::assertNotNull($czech);
        self::assertNotNull($polish);

        self::assertSame('Kolagenový krém', $czech->getName());
        self::assertSame('Krem kolagenowy', $polish->getName());
        self::assertSame('Popis.', $czech->getDescription());
        self::assertNull($polish->getDescription());
    }

    #[Test]
    public function it_overwrites_rather_than_duplicates_an_existing_translation(): void
    {
        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());

        $product->translate('cs', 'První název', 'prvni-nazev');
        $product->translate('cs', 'Druhý název', 'druhy-nazev');

        self::assertCount(1, $product->getTranslations());
        self::assertSame('Druhý název', $product->getTranslation('cs')?->getName());
    }

    /**
     * Fallback is deliberately not the entity's job: resolving it needs the locale tree,
     * and the caller has to learn which locale answered so the response can disclose it.
     */
    #[Test]
    public function it_does_not_fall_back_to_another_locale(): void
    {
        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem');

        self::assertNull($product->getTranslation('pl'));
    }
}
