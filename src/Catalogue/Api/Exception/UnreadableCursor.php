<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Exception;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * The `after` cursor could not be read, or does not match the requested ordering.
 *
 * Distinguished from every other 400 by its type, because the client's remedy is specific
 * and unlike the others: restart the collection from its first page.
 */
final class UnreadableCursor extends BadRequestHttpException implements ProvidesApiProblem
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'unreadable-cursor',
            title: 'Unreadable pagination cursor',
            status: 400,
            metadata: new ProblemMetadata(parameter: 'after'),
        );
    }
}
