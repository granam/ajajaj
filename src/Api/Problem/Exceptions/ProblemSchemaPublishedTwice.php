<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem\Exceptions;

/** Refused rather than settled by precedence: registration order would then choose the docs. */
class ProblemSchemaPublishedTwice extends \LogicException
{
    public function __construct(string $schema, string $documentedBy, string $alreadyDocumentedBy)
    {
        parent::__construct(\sprintf(
            '%s and %s both publish the "%s" schema, so one would silently replace the other. '
            . 'If they describe one error, keep one; to change a description that is not yours, '
            . 'decorate its service by its dotted id, not by its class name. If they describe '
            . 'two errors, rename one error type.',
            $alreadyDocumentedBy,
            $documentedBy,
            $schema,
        ));
    }
}
