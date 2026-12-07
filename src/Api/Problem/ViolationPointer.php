<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

/**
 * Turns a validator's property path into the JSON Pointer a client is given.
 *
 * Symfony writes `translations[cs].slug`; RFC 6901 writes `/translations/cs/slug`. They
 * address the same member in two languages, and only one of them is ours to publish —
 * shipping the framework's dialect would make the wire format a fact about a dependency,
 * and a client would have to learn a syntax nothing standardises.
 *
 * One place, so no producer can invent a second spelling of the same address. The same
 * reasoning made ProblemMetadata::forParameter() a factory rather than an array literal.
 */
readonly class ViolationPointer
{
    /**
     * @param string $propertyPath a validator property path, e.g. `translations[cs].slug`,
     *                             or `''` for a violation about the object as a whole
     */
    public static function fromPropertyPath(string $propertyPath): string
    {
        if ($propertyPath === '') {
            // RFC 6901: the empty pointer addresses the whole document, which is exactly what
            // a class-level violation (a unique-entity constraint, say) is about. Publishing
            // `/` instead would name a member whose key is the empty string.
            return '';
        }

        $segments = \preg_split('/\.|\[/', \str_replace(']', '', $propertyPath));

        if ($segments === false) {
            throw new \LogicException(\sprintf('Could not read the property path "%s".', $propertyPath));
        }

        return '/' . \implode('/', \array_map(self::escape(...), \array_filter($segments, static fn(string $segment): bool => $segment !== '')));
    }

    /**
     * A top-level member of the body, named as the client spelt it.
     */
    public static function fromMemberName(string $member): string
    {
        return '/' . self::escape($member);
    }

    /**
     * RFC 6901 §3: `~` becomes `~0` and `/` becomes `~1`, in that order — reversing them
     * would turn a literal `~1` into a `/`.
     *
     * Neither character can occur in a property name today; a *key* can carry them, and a
     * locale-indexed collection is exactly where an arbitrary string becomes a segment.
     */
    private static function escape(string $segment): string
    {
        return \str_replace(['~', '/'], ['~0', '~1'], $segment);
    }
}
