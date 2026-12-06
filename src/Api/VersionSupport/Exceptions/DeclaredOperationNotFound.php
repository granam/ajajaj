<?php

declare(strict_types=1);

namespace Ajajaj\Api\VersionSupport\Exceptions;

/** A version declaration names an operation that no route carries. */
class DeclaredOperationNotFound extends \LogicException
{
    public function __construct(
        public readonly string $operation,
        public readonly string $declaredBy,
    ) {
        parent::__construct(\sprintf(
            '%s declares the API versions of "%s", but no route has that name. A declaration is '
            . 'keyed by route name, which for an API Platform operation is its `name:`; a typo '
            . 'there would narrow nothing.',
            $declaredBy,
            $operation,
        ));
    }
}
