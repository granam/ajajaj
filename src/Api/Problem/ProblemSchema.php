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
 * That is the whole difference between the two builds, and it is one-directional: debug adds
 * members, never removes one and never alters one a client branches on. So this schema
 * describes production exactly and debug by extension, and a body valid against it in one
 * environment is valid in the other.
 *
 * It describes the **envelope and the vocabulary**, never one problem type's own data.
 * `given` and `expected` are documented because every problem type uses them identically;
 * a product's `code` is not, because this is core and `product` is the catalogue's word. A
 * central list of every member any problem type can publish would be exactly the mapping
 * table this project refuses elsewhere — stale the first time someone adds an exception and
 * forgets the entry, and wrong for every problem that does not carry it, since this same
 * definition is used for the envelope *and* for each member of `errors`.
 *
 * A module documents its own types instead, through DocumentsProblemType, and those are
 * published as separate components. What keeps that honest for a client is `propertyNames`
 * plus `additionalProperties`: the schema states that unknown members are expected and how
 * they will be named, rather than implying the documented set is exhaustive.
 *
 * `errors` is optional, never required. RFC 9457 defines it as an array describing *each*
 * validation error, so it appears only on a body reporting several distinct failures — a
 * request breaking two rules at once, which both a query string and a request body can do.
 * A single failure is published as a plain problem, because wrapping it would make every
 * client unwrap a one-element array forever for the common case.
 *
 * Each member is a whole problem validated against this same definition, which is why
 * nothing domain-specific may enter it: one definition describing both the envelope and its
 * members would otherwise tell a client that a bad `limit` might carry a product.
 */
final class ProblemSchema
{
    public const string NAME = 'Problem';

    /**
     * Written out rather than concatenated from NAME: this is read inside an #[ApiResource]
     * attribute argument, and PHP rejects even constant concatenation there
     * ("Constant expression contains invalid operations").
     */
    public const string REF = '#/components/schemas/Problem';

    /**
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'type' => 'object',
            'description' => 'An error, per RFC 9457. Branch on `type`, never on `detail` — '
                . 'detail is prose and may be reworded at any time.',
            'required' => ['type', 'title', 'status', 'detail', 'metadata'],
            'additionalProperties' => true,
            'properties' => [
                'type' => [
                    'type' => 'string',
                    'format' => 'uri-reference',
                    'description' => 'Stable identifier for the error kind — the member to branch '
                        . 'on. Relative and the same in every deployment, so it identifies the '
                        . 'error rather than the host; do not dereference it.',
                    'example' => '/errors/unknown-sort-field',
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
                'metadata' => self::metadataDefinition(),
                'errors' => [
                    'type' => 'array',
                    'description' => 'Present only when the request failed in several distinct '
                        . 'ways. Each member is a whole problem with its own `type` to branch on, '
                        . 'so a client handles each failure on its own terms; the envelope above '
                        . 'only summarises. Absent for a single failure — the common case is not '
                        . 'wrapped in a one-element array.',
                    'items' => [
                        'type' => 'object',
                        'required' => ['type', 'title', 'status', 'detail', 'metadata'],
                        'additionalProperties' => true,
                        'properties' => [
                            'type' => [
                                'type' => 'string',
                                'format' => 'uri-reference',
                                'example' => '/errors/invalid-query-parameter',
                            ],
                            'title' => ['type' => 'string', 'example' => 'Invalid query parameter'],
                            'status' => ['type' => 'integer', 'example' => 400],
                            'detail' => [
                                'type' => 'string',
                                'example' => 'limit must be between 1 and 100, got 5000.',
                            ],
                            'metadata' => self::metadataDefinition(),
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Shared by the envelope and by each member of `errors`, because they are the same thing:
     * a member of that array is a whole problem, not a reduced one.
     *
     * @return array<string, mixed>
     */
    private static function metadataDefinition(): array
    {
        return [
            'type' => 'object',
            'description' => 'The machine-readable circumstances of this problem. `given` and '
                . '`expected` mean the same thing on every problem type and are documented here. '
                . 'Beyond them, members are specific to `type` — branch on that first, then read '
                . 'the schema published for that type (components named Problem<Type>). Members '
                . 'you do not recognise are normal and must be ignored rather than treated as an '
                . 'error, per RFC 9457 §3.2. Kept out of the top level so domain data is never '
                . 'mistaken for part of the envelope. Always present, empty when there is nothing '
                . 'to report.',
            'additionalProperties' => true,
            // RFC 9457 §4's own naming rule, published as a constraint rather than as prose:
            // a letter first, then ALPHA/DIGIT/underscore, three characters or more. It bounds
            // the openness above — an unrecognised member will still be named like this — and
            // it states that a punctuated key is not one, so `product.code` cannot come back
            // as a flat name pretending to be a nesting.
            //
            // Documentation, not enforcement: league/openapi-psr7-validator ignores
            // propertyNames, verified by feeding it a body with a dotted member, which it
            // accepted. So ApiMatchesDocumentationTest will not catch a violation of this —
            // the rule is asserted directly instead, and a client generator that does honour
            // the keyword gets the constraint.
            'propertyNames' => ['pattern' => '^[A-Za-z][A-Za-z0-9_]{2,}$'],
            'properties' => [
                'given' => [
                    'type' => 'object',
                    'description' => 'Where the offending input came from and what it was. The '
                        . 'location key names the kind — `parameter`, `header`, or `pointer` for '
                        . 'a field of a request body — so a client never has to guess which '
                        . 'addressing scheme it received.',
                    'additionalProperties' => true,
                    'properties' => [
                        'parameter' => [
                            'type' => 'string',
                            'description' => 'The query parameter at fault, when one is.',
                            'example' => 'sort',
                        ],
                        'header' => [
                            'type' => 'string',
                            'description' => 'The header at fault, when the input travelled in one.',
                            'example' => 'Accept',
                        ],
                        'pointer' => [
                            'type' => 'string',
                            'description' => 'An RFC 6901 JSON Pointer to the member of the request '
                                . 'body at fault, when the input travelled in one. The empty string '
                                . 'addresses the whole body, which is what a body that could not be '
                                . 'read at all reports.',
                            'example' => '/translations/cs/slug',
                        ],
                        'value' => [
                            // Every JSON scalar, because this echoes back whatever the client
                            // sent. `sort=price` is a string and `limit=5000` an integer —
                            // declaring only string made the contract test fail on limit,
                            // correctly, which is the whole reason that test exists. A request
                            // *body* widens it again: a member can arrive as null, which under
                            // merge-patch means "clear this" and is the one value that must
                            // survive to the client, and booleans and floats are ordinary
                            // there where a query string had only text.
                            'type' => ['string', 'integer', 'number', 'boolean', 'null'],
                            'description' => 'The rejected value, when the problem concerns one. '
                                . 'A structured value is named by its type rather than echoed, so '
                                . 'an error body cannot be inflated by the request that caused it.',
                            'example' => 'price',
                        ],
                    ],
                ],
                'expected' => [
                    'type' => 'object',
                    'description' => 'What the value had to satisfy. Always describes the single '
                        . '`given` beside it — a request breaking several rules is several '
                        . 'problems in `errors`, each with its own pair, so this never needs a '
                        . 'multi-parameter form.',
                    'additionalProperties' => true,
                    'properties' => [
                        'allowed' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'The values that would have been accepted, when enumerable.',
                            'example' => ['code', 'createdAt'],
                        ],
                        'minimum' => ['type' => 'integer', 'example' => 1],
                        'maximum' => ['type' => 'integer', 'example' => 100],
                    ],
                ],
            ],
        ];
    }
}
