<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Code;

/**
 * The one place a prefix becomes a sequence name.
 *
 * Stated once because two things need to agree on it and they fail differently when they
 * do not: `SequenceCodeGenerator` creates the sequence, and `CodeSequenceSchemaListener`
 * tells Doctrine to expect it. A second spelling would not error — the listener would
 * simply expect a sequence nobody creates while the created one stays an orphan, which is
 * the original bug with an extra step.
 */
final readonly class CodeSequenceName
{
    public static function forPrefix(string $prefix): string
    {
        return \sprintf('%s_code_seq', $prefix);
    }
}
