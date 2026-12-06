<?php

declare(strict_types=1);

namespace Ajajaj\Api\Exceptions;

/**
 * Refused at metadata build rather than stripped: dropping the format would silently answer
 * 406 or fall back to one nobody declared, and keeping it would 500 when it is negotiated.
 */
class OperationOffersUnencodableFormat extends \LogicException
{
    /**
     * @param list<string> $unencodable
     */
    public function __construct(string $resourceClass, string $operationName, array $unencodable)
    {
        parent::__construct(\sprintf(
            'The operation "%s" of %s declares or inherits output formats nothing here can encode '
            . '(%s). Remove them from its outputFormats or formats, its resource\'s formats or '
            . 'outputFormats, or api_platform.formats, whichever it came from, or register a '
            . 'serializer encoder.',
            $operationName,
            $resourceClass,
            \implode(', ', $unencodable),
        ));
    }
}
