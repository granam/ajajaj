<?php

declare(strict_types=1);

namespace Ajajaj\Api\QueryParameter;

/**
 * Two modules claiming one parameter name on one operation.
 *
 * Not an API problem, because no request caused it and no client can act on it: it is a
 * wiring mistake, and the deployment is misconfigured whether or not anyone asks for that
 * parameter. So it is raised where the declarations are collected — at container compile,
 * via QueryParameterRegistryPass — and a container that would serve two meanings for one
 * name does not build.
 *
 * Resolved by renaming, deliberately, rather than by a precedence rule. Last-wins would make
 * the meaning of a parameter depend on service registration order, which is neither
 * published nor stable; first-wins would silently ignore a plugin's declaration while still
 * accepting the name, so the plugin's own reads would return another module's value. Both
 * turn a visible build failure into a wrong answer at runtime.
 */
final class DuplicateQueryParameter extends \LogicException
{
    public function __construct(
        public readonly string $parameter,
        public readonly OperationName $operation,
        public readonly string $declaredBy,
    ) {
        parent::__construct(\sprintf(
            'Two modules declare the query parameter "%s" on %s; %s is the second. '
            . 'Rename one — a name cannot carry two meanings on one operation, and choosing '
            . 'between them by registration order would decide it invisibly.',
            $parameter,
            $operation->value,
            $declaredBy,
        ));
    }
}
