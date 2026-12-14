<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\DataFixtures;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Psr\Clock\ClockInterface;

/**
 * Development catalogue, shaped like the real shop the design is tested against, not like generic
 * demo data: Czech names, CZK prices in minor units, product codes in the shop's own
 * numeric style, and one deliberately half-translated product so the locale-fallback
 * path is exercised by simply opening the API.
 */
class CatalogueFixtures extends Fixture implements DependentFixtureInterface
{
    public function __construct(
        private readonly ClockInterface $clock,
    ) {}

    /**
     * @return list<class-string>
     */
    public function getDependencies(): array
    {
        return [LocaleFixtures::class];
    }

    /**
     * @var list<array{code: string, price: int, cs: array{0: string, 1: string, 2: string}, pl?: array{0: string, 1: string}, available?: bool}>
     */
    private const array PRODUCTS = [
        [
            'code' => '1560',
            'price' => 47000,
            'cs' => ['ACME Collagen Peptide Cream', 'acme-collagen-peptide-cream', 'Hutný noční krém s kolagenem pro unavenou pleť.'],
            'pl' => ['ACME Krem kolagenowy z peptydami', 'acme-krem-kolagenowy-peptydy'],
        ],
        [
            'code' => '1350',
            'price' => 62000,
            'cs' => ['BRIGHTFERN Lifting Cream', 'brightfern-lifting-cream', 'Lehký denní krém, který pleť vypne a zpevní.'],
        ],
        [
            'code' => '1720',
            'price' => 31500,
            'cs' => ['CALMWELL Vital Day Cream', 'calmwell-vital-day-cream', 'Zklidňující krém pro citlivou pleť na celý den.'],
            // Deliberately unsellable, for the same reason one product is half-translated:
            // the out-of-stock path is visible by opening the API rather than by contriving
            // a request. A catalogue where everything is available never shows the state a
            // storefront most needs to render differently.
            'available' => false,
        ],
    ];

    public function load(ObjectManager $manager): void
    {
        $createdAt = $this->clock->now();

        foreach (self::PRODUCTS as $index => $definition) {
            // Staggered a minute apart, oldest first, so `?sort=createdAt` visibly orders
            // the development catalogue. Loaded in one transaction, every product would
            // otherwise share an instant and the sort would look broken while being right.
            $product = new Product(
                $definition['code'],
                new Money($definition['price'], 'CZK'),
                $createdAt->modify(\sprintf('+%d minutes', $index)),
            );

            if (($definition['available'] ?? true) === false) {
                $product->getDefaultVariant()->setAvailable(false);
            }

            [$name, $slug, $description] = $definition['cs'];
            $product->translate('cs', $name, $slug, $description);

            // Deliberately partial: only one product carries Polish, and it carries no
            // Polish description. That is what makes the fallback visible in a response.
            if (isset($definition['pl'])) {
                [$polishName, $polishSlug] = $definition['pl'];
                $product->translate('pl', $polishName, $polishSlug);
            }

            $manager->persist($product);
        }

        $manager->flush();
    }
}
