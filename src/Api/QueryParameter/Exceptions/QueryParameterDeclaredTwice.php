<?php

declare(strict_types=1);

namespace Ajajaj\Api\QueryParameter\Exceptions;

use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Api\QueryParameter\QueryParameterRegistryPass;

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
class QueryParameterDeclaredTwice extends \LogicException
{
    /**
     * Both declaring classes are named, in the order they were collected.
     *
     * Naming only the second one made the message point at whichever class the container
     * happened to reach first — routinely a core declaration the author never touched, whose
     * file is the one they should *not* rename. A collision is resolved by editing one of two
     * files, so the message has to name both of them.
     */
    public function __construct(
        public readonly string $parameter,
        public readonly OperationName $operation,
        public readonly string $declaredBy,
        public readonly string $alreadyDeclaredBy,
    ) {
        parent::__construct(\sprintf(
            'Both %s and %s declare the query parameter "%s" on %s. Rename it in one of them '
            . '— a name cannot carry two meanings on one operation, and choosing between them '
            . 'by registration order would decide it invisibly.',
            $alreadyDeclaredBy,
            $declaredBy,
            $parameter,
            $operation->value,
        ));
    }
}
