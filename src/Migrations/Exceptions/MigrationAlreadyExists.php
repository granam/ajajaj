<?php

declare(strict_types=1);

namespace Ajajaj\Migrations\Exceptions;

/**
 * A migration already exists at the generated path.
 *
 * Refused rather than overwritten: the filename carries a one-second timestamp, so two diffs
 * taken in the same second with the same label collide — and the callers use fixed labels
 * (`rename-me`, `ci-check`), which is exactly the case that collides. Silently replacing the
 * first would discard a migration someone had just generated.
 */
class MigrationAlreadyExists extends \RuntimeException
{
    public function __construct(string $path)
    {
        parent::__construct(\sprintf(
            'A migration already exists at "%s". Rename or remove it, or wait a second and '
            . 'generate again — the filename resolves to one second.',
            $path,
        ));
    }
}
