<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Api\Problem;

use Ajajaj\Api\Problem\DocumentsProblemType;
use Ajajaj\Authorization\Exceptions\PermissionDenied;

/**
 * What a `permission-denied` body carries beyond the standard members.
 *
 * Lives in Ajajaj\Authorization because `permission` is authorization's word. Core's
 * ProblemSchema documents the envelope and the given/expected vocabulary — `allowed`,
 * `minimum`, `maximum` — and must not learn this one: that same definition describes both the
 * envelope *and* every member of `errors`, so adding `permission` there would tell a client
 * that a bad `limit` may carry one.
 */
readonly class PermissionDeniedDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return PermissionDenied::class;
    }

    public function metadataProperties(): array
    {
        return [
            'expected' => [
                'type' => 'object',
                'description' => 'What would have been accepted. For this type, the one permission '
                    . 'the account was missing — not the set it holds, which names nothing the '
                    . 'client can act on and would publish an account\'s entitlements into an '
                    . 'error body.',
                'additionalProperties' => true,
                'properties' => [
                    'permission' => [
                        'type' => 'string',
                        'description' => 'The permission this operation requires, as '
                            . 'module.resource:operation.',
                        'example' => 'catalogue.product:write',
                    ],
                ],
            ],
        ];
    }

    public function description(): string
    {
        return 'The request carried a valid credential whose holder is not entitled to this '
            . 'operation. Distinct from authentication-required: retrying with the same '
            . 'credential will never succeed, because what failed is a rule about the holder '
            . 'rather than the absence of one.';
    }
}
