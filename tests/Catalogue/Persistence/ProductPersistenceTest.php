<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Persistence;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Tests\Factory\ProductFoundryFactory;
use Ajajaj\Tests\FixedClock;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Exercises the mapping rather than the entity: an embeddable that does not round-trip,
 * or a unique index that is not actually created, only shows up against a real database.
 */
class ProductPersistenceTest extends KernelTestCase
{
    use Factories;

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    #[Test]
    public function it_round_trips_a_product_with_its_variant_and_translations(): void
    {
        self::bootKernel();

        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Popis.');

        $entityManager = $this->entityManager();
        $entityManager->persist($product);
        $entityManager->flush();
        $entityManager->clear();

        $loaded = $entityManager->getRepository(Product::class)->findOneBy(['code' => '1560']);

        self::assertNotNull($loaded);
        self::assertCount(1, $loaded->getVariants());
        self::assertTrue($loaded->getDefaultVariant()->getPrice()->equals(new Money(47000, 'CZK')));
        self::assertSame('Kolagenový krém', $loaded->getTranslation('cs')?->getName());
    }

    #[Test]
    public function it_refuses_two_products_with_the_same_code(): void
    {
        self::bootKernel();

        $entityManager = $this->entityManager();
        $entityManager->persist(new Product('1560', new Money(47000, 'CZK'), FixedClock::instant()));
        $entityManager->flush();

        $entityManager->persist(new Product('1560', new Money(9900, 'CZK'), FixedClock::instant()));

        $this->expectException(UniqueConstraintViolationException::class);

        $entityManager->flush();
    }

    /**
     * Two products may share a slug across locales but never within one — otherwise
     * /kolagen is ambiguous in Czech.
     */
    #[Test]
    public function it_refuses_two_products_sharing_a_slug_in_one_locale(): void
    {
        self::bootKernel();

        $entityManager = $this->entityManager();

        $first = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $first->translate('cs', 'První', 'stejny-slug');
        $entityManager->persist($first);
        $entityManager->flush();

        $second = new Product('1350', new Money(9900, 'CZK'), FixedClock::instant());
        $second->translate('cs', 'Druhý', 'stejny-slug');
        $entityManager->persist($second);

        $this->expectException(UniqueConstraintViolationException::class);

        $entityManager->flush();
    }

    #[Test]
    public function the_factory_produces_a_persistable_product(): void
    {
        self::bootKernel();

        $product = ProductFoundryFactory::createOne();

        self::assertNotNull($product->getId());
        self::assertCount(1, $product->getVariants());
        self::assertNotNull($product->getTranslation('cs'));
    }
}
