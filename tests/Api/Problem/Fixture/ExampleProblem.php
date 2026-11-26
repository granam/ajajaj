<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\Problem\Fixture;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class ExampleProblem extends BadRequestHttpException implements ProvidesApiProblem
{
    public function __construct(private readonly ?ProblemMetadata $metadata = null)
    {
        parent::__construct('Something is wrong.');
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(400, $this->metadata);
    }
}
