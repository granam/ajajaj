<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Authorization;

use Ajajaj\Authorization\Permission\CrudPermissions;
use Ajajaj\Authorization\Permission\DeclaresPermissions;

/**
 * What the catalogue lets anyone be allowed to do.
 *
 * **The catalogue declares through the same interface a plugin would**, rather than core
 * keeping its permissions as constants and offering declaration only to everyone else. A
 * mechanism core exempts itself from is one nobody exercises: the day a plugin's
 * declaration failed to reach the vocabulary, nothing in core would have been using the
 * path that broke. The same argument that made CatalogueQueryParameters a declaration.
 *
 * Generated from the resource rather than written out, so `read`, `write` and `delete`
 * cannot drift apart in spelling and a verb added later reaches products without anyone
 * revisiting this file.
 *
 * Only `product` today. Variants have no endpoint of their own yet and would need one
 * before a permission over them meant anything — a name nobody can require is a promise
 * with nothing behind it.
 */
final readonly class CataloguePermissions implements DeclaresPermissions
{
    public function permissions(): array
    {
        return CrudPermissions::for('catalogue', 'product');
    }
}
