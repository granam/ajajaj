<?php

declare(strict_types=1);

namespace Ajajaj\Migrations\Exceptions;

use Doctrine\DBAL\Platforms\AbstractPlatform;

/**
 * A migration declared a sequence on a platform that has none.
 *
 * Refused rather than left to DBAL, which is the whole point: `AbstractPlatform::getAlterSchemaSQL()`
 * — the method the renderer uses — wraps its sequence branches in `if supportsSequences()` and
 * so omits the object without a word. The migration would then be recorded as executed against
 * a database missing something the mapping expects.
 *
 * The remedy is not to make the sequence portable. A sequence is a *guarantee* rather than a
 * spelling — `nextval` never returns a value twice, even when the surrounding transaction rolls
 * back — so an engine without one needs a different mechanism and a decision about what it does
 * for two concurrent creates. See docs/database-engine.md.
 */
class SequencesNotSupported extends \RuntimeException
{
    public function __construct(string $name, AbstractPlatform $platform)
    {
        parent::__construct(\sprintf(
            'Cannot declare the sequence "%s": %s has none. Ask supportsSequences() before '
            . 'declaring one, so a migration serving several engines skips it where it cannot '
            . 'exist — and replace whatever drew from it, since a sequence is a guarantee '
            . 'rather than a spelling.',
            $name,
            $platform::class,
        ));
    }
}
