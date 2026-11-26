<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\Problem\Fixture;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class ExampleProblem extends BadRequestHttpException implements ProvidesApiProblem
{
    /** @param int $status what apiProblem() says, whatever the HTTP exception around it says */
    public function __construct(
        private readonly ?ProblemMetadata $metadata = null,
        private readonly int $status = 400,
    ) {
        parent::__construct('Something is wrong.');
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem($this->status, $this->metadata);
    }
}
