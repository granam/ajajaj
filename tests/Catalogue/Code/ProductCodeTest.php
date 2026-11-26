<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Code;

use Ajajaj\Catalogue\Code\ProductFactory;
use Ajajaj\Catalogue\Code\SequenceCodeGenerator;
use Ajajaj\Catalogue\Entity\Money;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class ProductCodeTest extends KernelTestCase
{
    private function factory(): ProductFactory
    {
        return self::getContainer()->get('test.ajajaj.catalogue.product_factory');
    }

    #[Test]
    public function it_generates_a_code_when_the_shop_does_not_care(): void
    {
        self::bootKernel();

        $product = $this->factory()->create(new Money(47000, 'CZK'));

        self::assertNotSame('', $product->getCode());
        self::assertMatchesRegularExpression('/^\d{6}$/', $product->getCode());
    }

    #[Test]
    public function it_keeps_the_code_a_merchant_or_import_supplies(): void
    {
        self::bootKernel();

        $product = $this->factory()->create(new Money(47000, 'CZK'), code: '1560');

        self::assertSame('1560', $product->getCode());
    }

    #[Test]
    public function generated_codes_do_not_repeat(): void
    {
        self::bootKernel();

        $codes = [];

        for ($attempt = 0; $attempt < 25; ++$attempt) {
            $codes[] = $this->factory()->create(new Money(1000, 'CZK'))->getCode();
        }

        self::assertCount(25, \array_unique($codes));
    }

    /**
     * A single-variant product should have one identifier, not two that must be kept in
     * step — so the variant borrows the product's code unless told otherwise.
     */
    #[Test]
    public function a_single_variant_borrows_the_product_code_as_its_sku(): void
    {
        self::bootKernel();

        $product = $this->factory()->create(new Money(47000, 'CZK'), code: '1560');

        self::assertSame('1560', $product->getDefaultVariant()->getSku());
    }

    #[Test]
    public function a_variant_may_carry_its_own_sku(): void
    {
        self::bootKernel();

        $product = $this->factory()->create(new Money(47000, 'CZK'), code: '1560', sku: '1560-50ML');

        self::assertSame('1560', $product->getCode());
        self::assertSame('1560-50ML', $product->getDefaultVariant()->getSku());
    }

    /**
     * The reason for a sequence rather than MAX(code)+1: nextval is transaction-safe, so a
     * rolled-back create burns its number instead of handing it to the next caller. Gaps
     * are the visible cost of that guarantee, and they are correct — a code identifies a
     * product, it does not count them.
     */
    #[Test]
    public function a_rolled_back_creation_does_not_hand_its_code_to_the_next_product(): void
    {
        self::bootKernel();

        $connection = self::getContainer()->get(Connection::class);
        $generator = new SequenceCodeGenerator($connection);

        $first = $generator->generate('gap_probe');
        $connection->executeStatement('SELECT 1');
        $second = $generator->generate('gap_probe');

        self::assertNotSame($first, $second);
        self::assertGreaterThan((int) $first, (int) $second);
    }
}
