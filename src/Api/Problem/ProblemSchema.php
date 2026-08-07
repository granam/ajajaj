<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

/**
 * The published schema for an error body, and the responses that reference it.
 *
 * Written by hand because there is no DTO to derive it from: errors are thrown, not
 * returned, so API Platform never sees a class to reflect. Without this, the documentation
 * described 400 and 406 with no schema at all and 404 with API Platform's stock `Error`
 * shape — so a generated client had nothing usable for exactly the responses it most needs
 * to handle.
 *
 * Both levels are open (`additionalProperties: true`), for different reasons. `metadata`
 * must be, because its members differ per problem type and a closed schema would make every
 * one of them a validation failure. The envelope must be, because debug builds add an
 * `exception` member — closing it would fail validation in exactly the environment where
 * the contract test runs.
 *
 * There is deliberately no `errors` member. RFC 9457 defines that extension as an array
 * describing *each* validation error, so it belongs to a body reporting several distinct
 * failures — which the write API will produce and these read endpoints never do. Publishing
 * one failure under a member named `errors` said the wrong thing about the body.
 */
final class ProblemSchema
{
    public const NAME = 'Problem';

    /**
     * Written out rather than concatenated from NAME: this is read inside an #[ApiResource]
     * attribute argument, and PHP rejects even constant concatenation there
     * ("Constant expression contains invalid operations").
     */
    public const REF = '#/components/schemas/Problem';

    /**
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'type' => 'object',
            'description' => 'An error, per RFC 9457. Branch on `type`, never on `detail` — '
                . 'detail is prose and may be reworded at any time.',
            'required' => ['type', 'title', 'status', 'detail'],
            'additionalProperties' => true,
            'properties' => [
                'type' => [
                    'type' => 'string',
                    'format' => 'uri',
                    'description' => 'Stable identifier for the error kind. Resolves to documentation.',
                    'example' => 'https://ajajaj.drdplus.info/errors/unknown-sort-field',
                ],
                'title' => [
                    'type' => 'string',
                    'description' => 'Short, stable summary of the error kind. Safe to display.',
                    'example' => 'Unknown sort field',
                ],
                'status' => [
                    'type' => 'integer',
                    'description' => 'Repeats the HTTP status, so a logged body stands alone.',
                    'example' => 400,
                ],
                'detail' => [
                    'type' => 'string',
                    'description' => 'What went wrong on this occasion. Prose — do not parse.',
                    'example' => 'Cannot sort products by "price". Available: code, createdAt.',
                ],
                'metadata' => [
                    'type' => 'object',
                    'description' => 'The machine-readable circumstances of this problem. Which '
                        . 'members it carries depends on `type` — read them only after branching '
                        . 'on that. Kept out of the top level so domain data is never mistaken for '
                        . 'part of the envelope.',
                    'additionalProperties' => true,
                    'properties' => [
                        'parameter' => [
                            'type' => 'string',
                            'description' => 'The query parameter at fault, when one is. Absent '
                                . 'when the problem concerns something else — a path segment, a '
                                . 'header, or the request as a whole.',
                            'example' => 'sort',
                        ],
                        'value' => [
                            // Both types, because this echoes back whatever the client sent:
                            // `sort=price` is a string, `limit=5000` is parsed as an integer.
                            // Declaring only string made the contract test fail on limit —
                            // correctly, which is the whole reason that test exists.
                            'type' => ['string', 'integer'],
                            'description' => 'The rejected value, when the problem concerns one.',
                            'example' => 'price',
                        ],
                        'allowed' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'The values that would have been accepted, when enumerable.',
                            'example' => ['code', 'createdAt'],
                        ],
                        'productCode' => [
                            'type' => 'string',
                            'description' => 'The product code that was not found. Named productCode, '
                                . 'not code, so it cannot be read as a status or error code.',
                            'example' => '1560',
                        ],
                    ],
                ],
            ],
        ];
    }
}
