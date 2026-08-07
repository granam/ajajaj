<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

/**
 * The machine-readable circumstances of one problem.
 *
 * Not called `errors`: this is not a list of failures, it is the supporting data for a
 * single one. RFC 9457 introduces its `errors` extension as "an array that describes the
 * details of each validation error" — several distinct failures — while data about one
 * problem is its `balance` example, a plain member of that problem type. Naming this
 * `errors` said the wrong thing about a body containing exactly one error.
 *
 * Published under `metadata` rather than spread across the top level, so a domain field
 * never sits beside `status` and read as part of the error protocol — a product's bare
 * `code` next to an HTTP `status` looks like a response code and is not one.
 */
final readonly class ProblemMetadata
{
    /**
     * @param string|null          $parameter the query parameter at fault, when one is.
     *                                        SmartBear's problems-registry convention; the RFC
     *                                        defines only `pointer`, a JSON Pointer into a
     *                                        request body, which these are not
     * @param string|int|null      $value     what the client actually sent
     * @param array<string, mixed> $extra     anything else this problem type publishes —
     *                                        `allowed`, `minimum`, `productCode`. Merged in
     *                                        rather than nested again, so metadata is one flat
     *                                        object. Names must be self-describing:
     *                                        `productCode`, never `code`
     */
    public function __construct(
        public ?string $parameter = null,
        public string|int|null $value = null,
        public array $extra = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        // Null members are omitted rather than published as null: a client checking
        // `if (metadata.parameter)` should not have to distinguish absent from null, and a
        // problem about a path segment carries no parameter at all.
        return \array_filter(
            ['parameter' => $this->parameter, 'value' => $this->value] + $this->extra,
            static fn (mixed $member): bool => $member !== null,
        );
    }
}
