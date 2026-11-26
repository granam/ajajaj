<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Translation;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Translation\Exceptions\ProductLacksTranslation;
use Ajajaj\Catalogue\Translation\TranslationResolver;
use Ajajaj\Tests\FixedClock;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Uses the real database because the chain is database state: the point of the test is
 * that the locale tree drives resolution, and a mocked tree would only prove the mock.
 */
class LocaleChainTranslationResolverTest extends KernelTestCase
{
    private function resolver(): TranslationResolver
    {
        return self::getContainer()->get('test.ajajaj.catalogue.translation_resolver');
    }

    private function givenLocaleTree(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $czech = new Locale('cs', default: true);
        $entityManager->persist($czech);
        $entityManager->persist(new Locale('sk', parent: $czech));
        $entityManager->persist(new Locale('pl'));
        $entityManager->flush();
    }

    private function product(): Product
    {
        return new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
    }

    #[Test]
    public function it_returns_the_requested_locale_when_it_exists(): void
    {
        self::bootKernel();
        $this->givenLocaleTree();

        $product = $this->product();
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem');

        $resolved = $this->resolver()->resolve($product, 'cs');

        self::assertSame('Kolagenový krém', $resolved->translation->getName());
        self::assertSame('cs', $resolved->actualLocale);
        self::assertFalse($resolved->isFallback());
    }

    #[Test]
    public function it_falls_back_to_the_parent_locale_and_says_so(): void
    {
        self::bootKernel();
        $this->givenLocaleTree();

        $product = $this->product();
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem');

        $resolved = $this->resolver()->resolve($product, 'sk');

        self::assertSame('Kolagenový krém', $resolved->translation->getName());
        self::assertSame('sk', $resolved->requestedLocale);
        self::assertSame('cs', $resolved->actualLocale);
        self::assertTrue($resolved->isFallback());
    }

    #[Test]
    public function it_prefers_its_own_translation_over_the_parents(): void
    {
        self::bootKernel();
        $this->givenLocaleTree();

        $product = $this->product();
        $product->translate('cs', 'Český název', 'cesky-nazev');
        $product->translate('sk', 'Slovenský názov', 'slovensky-nazov');

        $resolved = $this->resolver()->resolve($product, 'sk');

        self::assertSame('Slovenský názov', $resolved->translation->getName());
        self::assertFalse($resolved->isFallback());
    }

    /**
     * Polish has no parent, so the only remaining candidate is the shop default.
     */
    #[Test]
    public function it_falls_back_to_the_shop_default_when_there_is_no_parent(): void
    {
        self::bootKernel();
        $this->givenLocaleTree();

        $product = $this->product();
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem');

        $resolved = $this->resolver()->resolve($product, 'pl');

        self::assertSame('cs', $resolved->actualLocale);
        self::assertTrue($resolved->isFallback());
    }

    #[Test]
    public function it_refuses_to_invent_a_name_when_nothing_matches(): void
    {
        self::bootKernel();
        $this->givenLocaleTree();

        $this->expectException(ProductLacksTranslation::class);

        $this->resolver()->resolve($this->product(), 'pl');
    }

    /**
     * An unknown locale has no row and therefore no parent — it must still resolve to the
     * default rather than blowing up on a missing lookup.
     */
    #[Test]
    public function it_handles_a_locale_it_has_never_heard_of(): void
    {
        self::bootKernel();
        $this->givenLocaleTree();

        $product = $this->product();
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem');

        $resolved = $this->resolver()->resolve($product, 'fr');

        self::assertSame('cs', $resolved->actualLocale);
        self::assertTrue($resolved->isFallback());
    }
}
