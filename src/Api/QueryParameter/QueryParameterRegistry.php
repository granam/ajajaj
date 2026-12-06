<?php

declare(strict_types=1);

namespace Ajajaj\Api\QueryParameter;

use Ajajaj\Api\QueryParameter\Exceptions\QueryParameterDeclaredTwice;

/**
 * The union of every module's declarations, asked per operation.
 *
 * Replaces the providers' `ACCEPTED_PARAMETERS` constants. What a provider asks for is
 * unchanged — the list of names this endpoint accepts — but the answer now comes from
 * whoever declared them rather than from a constant only the catalogue could edit.
 *
 * Deliberately not a service a hook can write to at request time. The declarations are
 * collected from a tagged iterator built at container compile, so the accepted set is a fact
 * about the deployment rather than about one request — which is what lets it be published in
 * `/openapi` and refused consistently, and what keeps it safe under worker mode, where a
 * registry that accumulated per-request state would leak one customer's parameters into the
 * next request.
 */
readonly class QueryParameterRegistry
{
    /** @var array<string, array<string, QueryParameter>> */
    private array $byOperation;

    /**
     * @param iterable<DeclaresQueryParameters> $declarations
     *
     * @throws \Ajajaj\Api\QueryParameter\Exceptions\QueryParameterDeclaredTwice when two modules claim one name on one operation
     */
    public function __construct(iterable $declarations = [])
    {
        $byOperation = [];

        // Which class declared each name, kept only so a collision can name both files
        // rather than just the one that lost. Discarded once the loop is done.
        $declaredBy = [];

        foreach ($declarations as $declaration) {
            foreach ($declaration->queryParameters() as $parameter) {
                $operation = $parameter->operation->value;

                // Stored under the wire name, because that is the string a request carries
                // and every lookup here answers a question about a request.
                //
                // But collisions are detected on the *base* name, and the difference is
                // load-bearing: two modules declaring `warehouse`, one scalar and one
                // multi-value, produce two distinct wire names and so collided with nothing.
                // Both spellings then became accepted, which silently switched off the shape
                // discipline for that name — the endpoint took `warehouse` and `warehouse[]`
                // alike, and neither module got the error that would have told it another had
                // claimed the name. A collision must fail the container build whichever
                // shapes the two declarations chose.
                $name = $parameter->wireName();
                $alreadyDeclaredBy = $declaredBy[$operation][$parameter->name] ?? null;

                if ($alreadyDeclaredBy !== null) {
                    throw new QueryParameterDeclaredTwice(
                        $parameter->name,
                        $parameter->operation,
                        $declaration::class,
                        $alreadyDeclaredBy,
                    );
                }

                $byOperation[$operation][$name] = $parameter;
                $declaredBy[$operation][$parameter->name] = $declaration::class;
            }
        }

        $this->byOperation = $byOperation;
    }

    /**
     * Every name this operation accepts, in declaration order.
     *
     * Published to a client as `expected.allowed` when it misspells one, so the order is the
     * order a reader sees — declaration order rather than sorted, which keeps a module's own
     * parameters together instead of interleaving them with core's.
     *
     * @return list<string>
     */
    public function acceptedNames(OperationName $operation): array
    {
        return \array_keys($this->byOperation[$operation->value] ?? []);
    }

    /**
     * @return list<QueryParameter>
     */
    public function forOperation(OperationName $operation): array
    {
        return \array_values($this->byOperation[$operation->value] ?? []);
    }

    /**
     * Whether this operation accepts the name, case-sensitively.
     *
     * The case-sensitivity is the point rather than an implementation detail: RFC 3986 makes
     * `countmode` and `countMode` different parameters, so a slip has to be refused rather
     * than helpfully accepted, or the strictness buys nothing.
     */
    public function accepts(OperationName $operation, string $name): bool
    {
        return isset($this->byOperation[$operation->value][$name]);
    }

    /**
     * The wire spelling this operation accepts for a parameter PHP parsed under that name, or
     * null when it has none. PHP strips the brackets, so the name alone cannot say which.
     */
    public function acceptedSpellingOf(OperationName $operation, string $name): ?string
    {
        foreach ([$name, $name . '[]'] as $candidate) {
            if ($this->accepts($operation, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Whether this operation's parameter of that wire name takes several values.
     *
     * Asked by the providers to decide which shape a value must arrive in: a `[]` name
     * requires an array and a bare name refuses one. Answers false for a name nobody
     * declared, which is not a judgement about it — an unknown name is refused as unknown
     * before its value is ever considered.
     */
    public function isMultiValue(OperationName $operation, string $name): bool
    {
        return $this->byOperation[$operation->value][$name]->multiValue ?? false;
    }

    /**
     * Whether this operation has a parameter of that name in *either* shape.
     *
     * The question the unknown-name check asks, and deliberately not the same as `accepts()`:
     * `availability` is not accepted — the accepted spelling is `availability[]` — but it is
     * not an unknown name either, and calling it one publishes the wrong remedy. It is a
     * known parameter in the wrong shape, which the shape check reports with the spelling to
     * use.
     *
     * Without this split, one mistake was answered as two problems: `?availability=in_stock`
     * reported an unknown parameter *and* a wrong shape, telling a client there were two
     * independent things to fix.
     */
    public function declaresInEitherShape(OperationName $operation, string $name): bool
    {
        return $this->accepts($operation, $name)
            || $this->accepts($operation, $name . '[]')
            || (\str_ends_with($name, '[]') && $this->accepts($operation, \substr($name, 0, -2)));
    }
}
