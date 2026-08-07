<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Exception;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * A query parameter was outside its permitted values — `limit=5000`, `count=maybe`.
 *
 * One type covering several parameters, with the parameter named in an extension member.
 * A type per parameter would multiply the vocabulary a client must know without telling it
 * anything `parameter` does not.
 */
final class InvalidQueryParameter extends BadRequestHttpException implements ProvidesApiProblem
{
    /**
     * @param string|int           $value      what the client actually sent. Carried so that
     *                                         `value` means the same thing on every parameter
     *                                         error — an unknown sort field publishes it, and a
     *                                         bad direction reading differently would make the
     *                                         member unusable without knowing which error it came
     *                                         from
     * @param array<string, mixed> $constraint what the value had to satisfy, e.g.
     *                                         ['minimum' => 1, 'maximum' => 100] or
     *                                         ['allowed' => ['none', 'estimate', 'exact']]
     */
    public function __construct(
        private readonly string $parameter,
        private readonly string|int $value,
        private readonly array $constraint,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'invalid-query-parameter',
            title: 'Invalid query parameter',
            status: 400,
            metadata: new ProblemMetadata(
                parameter: $this->parameter,
                value: $this->value,
                extra: $this->constraint,
            ),
        );
    }
}
