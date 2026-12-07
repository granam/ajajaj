<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Doctrine;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Doctrine\PostgresUuidV7EntityIdGenerator;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\CustomIdGenerator;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\UuidV7;

/**
 * PostgreSQL is the committed engine, but every point where that choice binds has to be a
 * seam a port can implement rather than a weld it has to fork. Identity is the sharpest of
 * those points: `uuidv7()` is PostgreSQL 18's, and other engines lack it or spell it otherwise.
 *
 * The seam works by naming a **service id** in `#[ORM\CustomIdGenerator]` rather than a
 * class. DoctrineBundle autoconfigures the `doctrine.id_generator` tag onto every
 * `AbstractIdGenerator`, collects them into a locator, and decorates the mapping driver to
 * resolve the attribute against it — so a port re-points one service and edits no entity.
 *
 * Most of the seam fails loudly if broken, which is worth knowing before writing elaborate
 * tests for it: because the attribute holds a string that is not a class, anything that
 * removes the service from the locator makes the ORM's fallback
 * (`new $definition['class']()`) throw `InvalidCustomGenerator` on the first persist. What
 * these pin down is the part that is *not* self-enforcing — that the mapping keeps naming a
 * service rather than drifting back to a class name, which would silently work on PostgreSQL
 * while ignoring any substituted generator.
 *
 * Assertions here are deliberately against `EntityIdGenerator`, not the PostgreSQL class,
 * wherever the property under test is the seam rather than this project's choice of engine.
 * A test that demands a v7 id from a substituted generator would fail the very port the seam
 * exists to enable.
 */
class EntityIdGeneratorSeamTest extends KernelTestCase
{
    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @param class-string $entity
     *
     * @return ClassMetadata<object>
     */
    private function metadataFor(string $entity): ClassMetadata
    {
        return $this->entityManager()->getClassMetadata($entity);
    }

    /**
     * The mapping has to name the *service id*, and this is the failure mode with no symptom:
     * a class name there is still constructible, so the ORM builds it and — on PostgreSQL —
     * gets exactly the right generator. Nothing fails until someone substitutes a generator
     * and finds it ignored, which is long after the change that caused it.
     */
    #[Test]
    public function the_mapping_names_a_service_rather_than_a_class(): void
    {
        $attributes = new \ReflectionProperty(Product::class, 'id')
            ->getAttributes(CustomIdGenerator::class);

        self::assertCount(1, $attributes, 'The shared identity trait must declare a custom id generator.');

        $named = $attributes[0]->newInstance()->class;

        self::assertSame('ajajaj.doctrine.entity_id_generator', $named);
        self::assertFalse(
            \class_exists($named),
            'The attribute must carry a service id, not a class name — a class name is silently '
            . 'constructed by the ORM and bypasses the container entirely.',
        );
    }

    /**
     * Exactly one service may carry the `doctrine.id_generator` tag for this class. The
     * `Ajajaj\` resource loader would otherwise register the generator a second time under
     * its FQCN and autoconfiguration would tag that too — leaving a port that re-points the
     * dotted id with a second, untouched service still producing PostgreSQL ids.
     */
    #[Test]
    public function only_one_service_offers_this_projects_id_generator(): void
    {
        self::bootKernel();

        self::assertSame(
            self::getContainer()->get('test.ajajaj.doctrine.entity_id_generator'),
            self::getContainer()->get('test.' . PostgresUuidV7EntityIdGenerator::class),
            'The FQCN must alias the dotted service, not be a second instance of it.',
        );
    }

    /**
     * End to end: whatever the container configured actually produces an identifier through
     * the entity's own metadata.
     */
    #[Test]
    public function the_configured_generator_produces_an_identifier(): void
    {
        self::bootKernel();

        $entityManager = $this->entityManager();

        self::assertNotNull(
            $this->metadataFor(Product::class)->idGenerator->generateId($entityManager, null),
        );
    }

    /**
     * This project's own choice, rather than the seam: the id comes from PostgreSQL rather
     * than from PHP, because UUIDv7 ordering across several FrankenPHP containers is only as
     * good as their clocks and one database has one clock.
     *
     * Asserted by giving the generator an entity manager whose connection cannot answer, and
     * requiring that it fails. The *value* cannot show this: comparing two generated ids
     * proves nothing (any two v7s differ), and comparing their timestamp prefixes proves
     * nothing either, because the container's PHP clock and PostgreSQL's agree to the
     * millisecond — a PHP-side generator produces an indistinguishable id. Verified, not
     * assumed. What separates the two implementations is that one needs the database and the
     * other does not.
     */
    #[Test]
    public function the_postgresql_generator_cannot_mint_an_identifier_without_the_database(): void
    {
        self::bootKernel();

        $unreachable = DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => '127.0.0.1',
            'port' => 1,
            'dbname' => 'nowhere',
            'user' => 'nobody',
            'password' => 'nobody',
        ]);

        $entityManager = new EntityManager($unreachable, $this->entityManager()->getConfiguration());

        $this->expectException(DbalException::class);

        new PostgresUuidV7EntityIdGenerator()->generate($entityManager);
    }

    /**
     * And the value it does produce, against a reachable database, is a v7.
     */
    #[Test]
    public function the_postgresql_generator_produces_a_uuid_v7(): void
    {
        self::bootKernel();

        self::assertInstanceOf(
            UuidV7::class,
            new PostgresUuidV7EntityIdGenerator()->generate($this->entityManager()),
            'Identity is UUIDv7, for index locality.',
        );
    }

    /**
     * An entity with a genuine natural key keeps it. Only a mapping that declares a custom
     * generator goes through the locator, so declaring none is still how an entity opts out.
     */
    #[Test]
    public function an_entity_with_a_natural_key_is_left_alone(): void
    {
        self::bootKernel();

        self::assertNull(
            $this->metadataFor(Locale::class)->customGeneratorDefinition,
            'Locale.code is a natural key and must not acquire a generated identifier.',
        );
    }
}
