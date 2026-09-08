<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Translation;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Translation\TranslationResolver;
use Ajajaj\Tests\FixedClock;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The resolver caches the locale table, and the container hands out one shared instance —
 * which under FrankenPHP worker mode lives as long as the worker, not as long as the
 * request. Every test that boots a kernel per test gets a cold cache and so cannot see
 * this; these hold **one** resolver across two resolutions, which is what a second request
 * in the same worker actually does.
 *
 * The reset is driven through the container's own `services_resetter` rather than by
 * calling `reset()` on the resolver, because the claim being pinned is that the *kernel*
 * clears it — `Kernel::handle()` marks services dirty and the next `boot()` resets them.
 * Calling the method directly would pass just as well with the `kernel.reset` tag missing,
 * which is the half most likely to be lost.
 */
final class LocaleCacheResetTest extends KernelTestCase
{
    private function resolver(): TranslationResolver
    {
        return self::getContainer()->get('test.ajajaj.catalogue.translation_resolver');
    }

    private function resetServices(): void
    {
        self::getContainer()->get('services_resetter')->reset();
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * Czech plus one other locale, so a resolution that lands on the second is visibly not
     * the shop default — which is the answer a stale table gives.
     */
    private function productTranslatedInto(string $locale, string $name, string $slug): Product
    {
        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem');
        $product->translate($locale, $name, $slug);

        return $product;
    }

    #[Test]
    public function a_locale_added_after_the_cache_was_warmed_still_reaches_its_parent(): void
    {
        self::bootKernel();
        $entityManager = $this->entityManager();

        $czech = new Locale('cs', default: true);
        $entityManager->persist($czech);
        $slovak = new Locale('sk', parent: $czech);
        $entityManager->persist($slovak);
        $entityManager->flush();

        $product = $this->productTranslatedInto('sk', 'Slovenský názov', 'slovensky-nazov');
        $resolver = $this->resolver();

        $resolver->resolve($product, 'cs');

        $entityManager->persist(new Locale('cs-MO', parent: $slovak));
        $entityManager->flush();

        $this->resetServices();

        $resolved = $resolver->resolve($product, 'cs-MO');

        self::assertSame('sk', $resolved->actualLocale);
    }

    /**
     * The other half of the same defect, and the one an operator hits without adding
     * anything: correcting an existing locale's fallback chain. A stale table keeps serving
     * the pre-change parent, so the correction appears to apply on some requests and not
     * others depending on which worker answers.
     */
    #[Test]
    public function a_re_parented_locale_falls_back_where_the_table_now_says(): void
    {
        self::bootKernel();
        $entityManager = $this->entityManager();

        $czech = new Locale('cs', default: true);
        $entityManager->persist($czech);
        $entityManager->persist(new Locale('sk', parent: $czech));
        $entityManager->flush();

        $product = $this->productTranslatedInto('pl', 'Krem kolagenowy', 'krem-kolagenowy');
        $resolver = $this->resolver();

        self::assertSame('cs', $resolver->resolve($product, 'sk')->actualLocale);

        $entityManager->persist(new Locale('pl'));
        $entityManager->flush();
        $entityManager->getConnection()->executeStatement(
            "UPDATE locale SET parent_code = 'pl' WHERE code = 'sk'",
        );

        // Only so this test observes the reset rather than the identity map — a worker
        // clears no entity manager between requests, and the fix does not need it to.
        $entityManager->clear();

        $this->resetServices();

        self::assertSame('pl', $resolver->resolve($product, 'sk')->actualLocale);
    }
}
