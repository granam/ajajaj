<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\Api\RateLimit\Exceptions\RateLimitExceeded;

readonly class RateLimitExceededDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return RateLimitExceeded::class;
    }

    public function metadataProperties(): array
    {
        return [
            'limit' => [
                'type' => 'object',
                'description' => 'The budget this request exceeded, per account.',
                'properties' => [
                    'requests' => ['type' => 'integer', 'minimum' => 1],
                    'seconds' => ['type' => 'integer', 'minimum' => 1],
                ],
                'required' => ['requests', 'seconds'],
            ],
        ];
    }

    public function description(): string
    {
        return 'This account made more limited requests than its budget allows. Nothing was '
            . 'carried out. Retry after the interval in Retry-After.';
    }
}
