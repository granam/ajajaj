<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\Problem;

use Ajajaj\Api\Problem\DeclaredProblemTypeRegistry;
use Ajajaj\Api\Problem\DeclaresProblemTypes;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProblemType;
use Ajajaj\Api\Problem\Rfc9457ProblemRenderer;
use Ajajaj\Tests\Api\Problem\Fixture\ExampleProblem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * How one problem's metadata is assembled, independent of any endpoint.
 *
 * Worth testing directly because the omission and grouping rules are invisible when correct:
 * a member published as null instead of omitted, or flattened instead of grouped, changes the
 * contract without failing anything an endpoint test would notice.
 */
class ProblemMetadataTest extends TestCase
{
    private static function renderer(): Rfc9457ProblemRenderer
    {
        return new Rfc9457ProblemRenderer(new DeclaredProblemTypeRegistry([
            new class implements DeclaresProblemTypes {
                public function problemTypes(): array
                {
                    return [ExampleProblem::class => new ProblemType('example-problem', 'Example problem')];
                }
            },
        ]));
    }

    /**
     * Decoded from JSON rather than read as the raw array, so these assertions see the
     * members a client sees — notably that empty metadata is published as `{}` and not `[]`.
     *
     * @return array<string, mixed>
     */
    private function render(?ProblemMetadata $metadata): array
    {
        $body = self::renderer()->render(new ExampleProblem($metadata), includeInternals: false);

        return \json_decode(\json_encode($body, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * The split that makes the members self-describing: flat, a reader had to know each name
     * to know whether it described what was sent or what was required.
     */
    #[Test]
    public function the_input_and_the_rule_it_broke_are_published_as_named_halves(): void
    {
        $body = $this->render(
            ProblemMetadata::forParameter('limit', 5000, ['minimum' => 1, 'maximum' => 100]),
        );

        self::assertSame(
            ['given' => ['parameter' => 'limit', 'value' => 5000], 'expected' => ['minimum' => 1, 'maximum' => 100]],
            $body['metadata'],
        );
    }

    /**
     * The location key names its kind rather than being flattened to one `parameter`: a
     * version travels in Accept, and a client must be able to tell a header from a query
     * parameter without knowing which error it is reading.
     */
    #[Test]
    public function an_input_from_a_header_says_so(): void
    {
        $body = $this->render(ProblemMetadata::forHeader('Accept', 'application/vnd.ajajaj.v9+json'));

        self::assertSame(
            ['header' => 'Accept', 'value' => 'application/vnd.ajajaj.v9+json'],
            $body['metadata']['given'],
        );
        self::assertArrayNotHasKey('parameter', $body['metadata']['given']);
    }

    /**
     * A client testing `if (metadata.given.value)` should not have to distinguish absent from
     * null — an unreadable cursor names its parameter but has no value worth echoing back.
     */
    #[Test]
    public function members_that_do_not_apply_are_omitted_rather_than_published_as_null(): void
    {
        $body = $this->render(ProblemMetadata::forParameter('after'));

        self::assertSame(['given' => ['parameter' => 'after']], $body['metadata']);
    }

    /**
     * Neither an input nor a rule, so outside both halves. Nesting it under `given` would say
     * the client sent it as a rejected value, which is not what a lookup failure means.
     *
     * Qualified by a real object rather than a prefixed or dotted name: `metadata.product.code`
     * is a path every client can walk, while `product.code` as a flat key is bracket-access
     * forever and reads as a nesting that is not there.
     */
    #[Test]
    public function data_that_is_neither_input_nor_rule_sits_outside_both_halves(): void
    {
        $body = $this->render(new ProblemMetadata(extra: ['product' => ['code' => '9999']]));

        self::assertSame(['product' => ['code' => '9999']], $body['metadata']);
    }

    /**
     * Published even with nothing in it. An absent member reads as though this build stripped
     * something and sends a developer looking for what they are missing; an empty object says
     * there was nothing to report, which is the actual answer.
     */
    #[Test]
    public function a_problem_without_metadata_publishes_an_empty_metadata_member(): void
    {
        self::assertSame([], $this->render(null)['metadata']);
        self::assertSame([], $this->render(new ProblemMetadata())['metadata']);
    }

    /**
     * `{}` rather than `[]`: the schema types metadata as an object, and a client reading
     * `metadata.given` in a typed language cannot decode an empty JSON array into one.
     */
    #[Test]
    public function empty_metadata_is_published_as_an_object_not_an_array(): void
    {
        $body = self::renderer()->render(
            new BadRequestHttpException('Something is wrong.'),
            includeInternals: false,
        );

        self::assertStringContainsString('"metadata":{}', \json_encode($body, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function an_integer_value_survives_as_an_integer(): void
    {
        $body = $this->render(ProblemMetadata::forParameter('limit', 5000));

        self::assertSame(5000, $body['metadata']['given']['value']);
    }
}
