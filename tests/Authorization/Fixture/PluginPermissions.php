<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Authorization\Fixture;

use Ajajaj\Authorization\Permission\CrudPermissions;
use Ajajaj\Authorization\Permission\DeclaresPermissions;
use Ajajaj\Authorization\Permission\Permission;

/**
 * A declaration from outside Ajajaj\Catalogue, so the vocabulary can be shown to be a union
 * rather than the catalogue's own list.
 *
 * Registered in config/services_test.yaml rather than constructed by a test, for the same
 * reason the recording hooks are: the tagged iterator is built at compile time, so a
 * declaration a test instantiated would never reach the registry — and the assertion would
 * then pass against a vocabulary that had never seen it.
 *
 * A wishlist because it is the example docs/auth.md uses for a plugin declaring its own
 * permissions, and because it is plausibly a plugin rather than something core would grow.
 */
final readonly class PluginPermissions implements DeclaresPermissions
{
    public function permissions(): array
    {
        return [...CrudPermissions::for('wishlist', 'wishlist'), Permission::everythingTo('wishlist', 'share')];
    }
}
