<?php

declare(strict_types=1);

namespace Ajajaj\Api\QueryParameter;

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
 * `/docs` and refused consistently, and what keeps it safe under worker mode, where a
 * registry that accumulated per-request state would leak one customer's parameters into the
 * next request.
 */
final readonly class QueryParameterRegistry
{
    /** @var array<string, array<string, QueryParameter>> */
    private array $byOperation;

    /**
     * @param iterable<DeclaresQueryParameters> $declarations
     *
     * @throws DuplicateQueryParameter when two modules claim one name on one operation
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
                $alreadyDeclaredBy = $declaredBy[$operation][$parameter->name] ?? null;

                if ($alreadyDeclaredBy !== null) {
                    throw new DuplicateQueryParameter(
                        $parameter->name,
                        $parameter->operation,
                        $declaration::class,
                        $alreadyDeclaredBy,
                    );
                }

                $byOperation[$operation][$parameter->name] = $parameter;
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
}
