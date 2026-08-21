<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

/**
 * The machine-readable circumstances of one problem.
 *
 * Two named halves, because a flat object could not say which of its members described the
 * client's input and which described the rule it broke: `parameter`, `value`, `allowed` and
 * `minimum` sat side by side and a reader had to know each name to know its role.
 *
 *     "given":    { "parameter": "limit", "value": 5000 },
 *     "expected": { "minimum": 1, "maximum": 100 }
 *
 * `given` says where the input came from and what it was; `expected` says what would have
 * been accepted. Both are singular by construction — one problem concerns one input. A
 * request that breaks several rules is several problems, published as an `errors` array of
 * whole problems, each with its own singular pair. That is why `expected` never needs a
 * multi-parameter form: the plurality lives one level up, in the member RFC 9457 defines
 * for it.
 *
 * Published under `metadata` rather than spread across the top level, so a domain field
 * never sits beside `status` and read as part of the error protocol — a product's bare
 * `code` next to an HTTP `status` looks like a response code and is not one.
 */
final readonly class ProblemMetadata
{
    /**
     * @param array<string, mixed> $given    where the offending input came from and what it
     *                                       was. The location key names the kind — `parameter`
     *                                       for a query parameter, `header` for one carried in
     *                                       a header, `pointer` (a JSON Pointer) for a field of
     *                                       a request body — beside `value`, what the client
     *                                       actually sent. Naming the kind rather than
     *                                       flattening it is what lets a client tell a query
     *                                       parameter from a body field without guessing
     * @param array<string, mixed> $expected what the value had to satisfy — `allowed`,
     *                                       `minimum`, `maximum`, `supported`. Absent when the
     *                                       problem is not about a value failing a rule
     * @param array<string, mixed> $extra    anything else this problem type publishes, and which
     *                                       is neither the input nor the rule — `product`, for
     *                                       instance, identifies what was looked for rather than
     *                                       describing a rejected value. Merged in at the top of
     *                                       metadata. A bare `code` must never appear here: beside
     *                                       an HTTP `status` it reads as a response code. Qualify
     *                                       it by nesting under the entity it belongs to
     *                                       (`product: {code: …}`) rather than by prefixing the
     *                                       name (`productCode`) or punctuating it
     *                                       (`product.code`) — a real object is the only form
     *                                       whose path works in every client, and the RFC asks
     *                                       extension names to stay within ALPHA, DIGIT and '_'
     */
    public function __construct(
        public array $given = [],
        public array $expected = [],
        public array $extra = [],
    ) {}

    /**
     * A problem about a query parameter, which is most of them.
     *
     * @param array<string, mixed> $expected
     */
    public static function forParameter(string $parameter, string|int|null $value = null, array $expected = []): self
    {
        return new self(
            given: \array_filter(
                ['parameter' => $parameter, 'value' => $value],
                static fn(mixed $member): bool => $member !== null,
            ),
            expected: $expected,
        );
    }

    /**
     * @param array<string, mixed> $expected
     */
    public static function forHeader(string $header, string $value, array $expected = []): self
    {
        return new self(
            given: ['header' => $header, 'value' => $value],
            expected: $expected,
        );
    }

    /**
     * A problem about a field of a request body, addressed by RFC 6901 JSON Pointer.
     *
     * The pointer is built by {@see ViolationPointer} rather than written at the throw site,
     * so one member never gets two spellings — which is why this is a factory at all, exactly
     * as forParameter() is.
     *
     * `value` is kept even when null, unlike forParameter(), which filters it out. Under
     * merge-patch semantics a member that arrived as `null` is not an absent value but the
     * one that means "clear this" — dropping it would erase the distinction the write
     * contract rests on, and leave `given` describing a member the client never sent.
     *
     * @param mixed                $value    what the client sent, already reduced to something
     *                                       publishable — a nested object echoed into an error
     *                                       body can be arbitrarily large
     * @param array<string, mixed> $expected what the value had to satisfy
     */
    public static function forPointer(string $pointer, mixed $value = null, array $expected = []): self
    {
        return new self(
            given: ['pointer' => $pointer, 'value' => $value],
            expected: $expected,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        // Empty halves are omitted rather than published as `{}`: a problem about a missing
        // product has no rejected input and no rule, and publishing two empty objects would
        // suggest the renderer lost them. This is the opposite choice from `metadata` itself,
        // which is always present — that one answers "did this build strip anything?", and a
        // half that is absent for a whole class of problem cannot answer it.
        return \array_filter([
            'given' => $this->given,
            'expected' => $this->expected,
        ] + $this->extra, static fn(mixed $member): bool => $member !== [] && $member !== null);
    }
}
