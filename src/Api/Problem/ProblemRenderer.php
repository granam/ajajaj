<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

interface ProblemRenderer
{
    /**
     * @return array<string, mixed> the RFC 9457 body
     */
    public function render(\Throwable $exception, bool $includeInternals): array;
}
