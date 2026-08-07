<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Ajajaj\Api\Problem\Rfc9457ProblemRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * How one problem's metadata is assembled, independent of any endpoint.
 *
 * Worth testing directly because the omission and merging rules are invisible when correct:
 * a member published as null instead of omitted, or nested instead of merged, changes the
 * contract without failing anything an endpoint test would notice.
 */
final class ProblemMetadataTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function render(?ProblemMetadata $metadata): array
    {
        $exception = new class($metadata) extends BadRequestHttpException implements ProvidesApiProblem {
            public function __construct(private readonly ?ProblemMetadata $metadata)
            {
                parent::__construct('Something is wrong.');
            }

            public function apiProblem(): ApiProblem
            {
                return new ApiProblem('invalid-query-parameter', 'Invalid query parameter', 400, $this->metadata);
            }
        };

        return (new Rfc9457ProblemRenderer('https://ajajaj.example/errors'))
            ->render($exception, includeInternals: false);
    }

    /**
     * A client testing `if (metadata.parameter)` should not have to distinguish absent from
     * null — and a problem about a path segment carries no parameter at all.
     */
    #[Test]
    public function members_that_do_not_apply_are_omitted_rather_than_published_as_null(): void
    {
        $body = $this->render(new ProblemMetadata(extra: ['productCode' => '9999']));

        self::assertSame(['productCode' => '9999'], $body['metadata']);
    }

    #[Test]
    public function a_problem_without_metadata_publishes_no_metadata_member(): void
    {
        self::assertArrayNotHasKey('metadata', $this->render(null));
        self::assertArrayNotHasKey('metadata', $this->render(new ProblemMetadata()));
    }

    /**
     * Extra members sit alongside parameter and value rather than nested again: metadata is
     * one flat object, so a client reads `allowed` the same way it reads `parameter`.
     */
    #[Test]
    public function extra_members_are_merged_into_the_metadata(): void
    {
        $body = $this->render(
            new ProblemMetadata(parameter: 'sort', value: 'price', extra: ['allowed' => ['code']]),
        );

        self::assertSame(
            ['parameter' => 'sort', 'value' => 'price', 'allowed' => ['code']],
            $body['metadata'],
        );
    }

    #[Test]
    public function an_integer_value_survives_as_an_integer(): void
    {
        $body = $this->render(new ProblemMetadata(parameter: 'limit', value: 5000));

        self::assertSame(5000, $body['metadata']['value']);
    }
}
