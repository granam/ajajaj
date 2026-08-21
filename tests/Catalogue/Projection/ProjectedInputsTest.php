<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Projection;

use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Catalogue\Projection\ProjectionInvalidationListener;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The invalidation listener names the variant fields whose change makes a projection stale,
 * as strings — Doctrine's changeset is keyed by field name and there is no type to check
 * them against.
 *
 * That makes them the one part of this design that rots silently. Rename `available` on the
 * entity and the listener simply stops matching: no error, no failing query, just a
 * catalogue whose availability filter answers from before the change. The behavioural tests
 * cannot catch it either, because they change a field and assert the *outcome* — and a
 * listener that re-projected on every change would pass them all.
 *
 * So the names are checked against the mapping directly.
 */
final class ProjectedInputsTest extends KernelTestCase
{
    /**
     * @return list<string>
     */
    private function declaredInputs(): array
    {
        $inputs = new \ReflectionClassConstant(ProjectionInvalidationListener::class, 'PROJECTED_INPUTS')
            ->getValue();

        self::assertIsArray($inputs);

        /** @var list<string> $inputs */
        return $inputs;
    }

    /**
     * Every name the listener watches is a field the ORM actually reports.
     *
     * `price.amount` is the interesting one: an embedded value object is flattened into
     * dotted field names, which is not guessable from the entity and is exactly the sort of
     * detail a refactor changes without noticing.
     */
    #[Test]
    public function every_watched_input_is_a_real_variant_field(): void
    {
        self::bootKernel();

        $metadata = self::getContainer()
            ->get(EntityManagerInterface::class)
            ->getClassMetadata(ProductVariant::class);

        foreach ($this->declaredInputs() as $input) {
            self::assertTrue(
                $metadata->hasField($input),
                \sprintf(
                    'The invalidation listener watches "%s", which ProductVariant no longer has — '
                    . 'a change to it would stop re-projecting, silently.',
                    $input,
                ),
            );
        }
    }

    /**
     * And the converse, which is the half that actually catches a *new* input: a field that
     * feeds a resolver but is not watched leaves the projection stale after it changes.
     *
     * Stated as an explicit expected set rather than derived, because the question "does this
     * field feed a resolver?" is not something the mapping knows — adding a field should make
     * this fail and force the answer to be given deliberately.
     */
    #[Test]
    public function the_watched_set_is_stated_deliberately(): void
    {
        self::assertSame(
            ['price.amount', 'price.currency', 'available'],
            $this->declaredInputs(),
            'A variant field was added or removed: decide whether a resolver reads it, then update this.',
        );
    }
}
