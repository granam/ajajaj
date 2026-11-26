<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

/**
 * An exception a client can receive. It gives the status and circumstances of its problem; the
 * published `type` and `title` are declared by its module, see {@see DeclaresProblemTypes}.
 */
interface ProvidesApiProblem
{
    public function apiProblem(): ApiProblem;
}
