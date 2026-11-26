<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Source\Exceptions;

/**
 * A client asked to sort or filter by something this source does not offer.
 *
 * Refused by name rather than ignored: silently dropping an unknown filter returns the
 * whole catalogue where the client expected a subset, and it looks like a working request.
 *
 * Carries the field and the allowed set as data, not only inside the message, so the API
 * layer can publish them as RFC 9457 extension members without parsing its own prose.
 */
class CriteriaFieldUnknown extends \InvalidArgumentException
{
    /**
     * @param list<string> $allowed
     */
    private function __construct(
        public readonly string $field,
        public readonly array $allowed,
        public readonly bool $isSort,
        string $message,
    ) {
        parent::__construct($message);
    }

    /**
     * @param list<string> $allowed
     */
    public static function sort(string $field, array $allowed): self
    {
        return new self($field, $allowed, isSort: true, message: \sprintf(
            'Cannot sort products by "%s". Available: %s.',
            $field,
            \implode(', ', $allowed),
        ));
    }

    /**
     * @param list<string> $allowed
     */
    public static function filter(string $field, array $allowed): self
    {
        return new self($field, $allowed, isSort: false, message: \sprintf(
            'Cannot filter products by "%s". Available: %s.',
            $field,
            \implode(', ', $allowed),
        ));
    }
}
