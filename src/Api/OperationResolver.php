<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use ApiPlatform\Metadata\HttpOperation;
use Symfony\Component\HttpFoundation\Request;

/**
 * The API Platform operation a request routes to, already at `kernel.request`, where the
 * `_api_operation` attribute is still empty and reading it silently finds nothing.
 */
interface OperationResolver
{
    public function resolve(Request $request): ?HttpOperation;
}
