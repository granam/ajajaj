<?php

declare(strict_types=1);

namespace Ajajaj\Authorization;

/**
 * Names the permission an operation requires.
 *
 * **An endpoint names a permission, never a role**: which roles hold it is a database row, so
 * a new role edits no endpoint. `docs/auth.md` gives the counter-example.
 *
 * **API Platform's own `security:` argument is deliberately not used**, even though it exists
 * and would work. It takes an ExpressionLanguage string evaluated at runtime — the same
 * stringly-typed policy one layer down, with the same inability to be checked before deploy.
 *
 * **Carried in an operation's `extraProperties` rather than written as a PHP attribute on it**,
 * because `#[ApiResource]` takes `Get`/`Post`/`Patch` instances in its `operations:` array and
 * there is nowhere to attach another attribute. The constant below is the key; the same shape
 * as `UnversionedRoute::DEFAULT`, and for the same reason — the claim travels on the thing it
 * describes, so it cannot outlive a rename.
 *
 * The value is a permission *name* rather than a Permission object because attribute and
 * metadata arguments must be constant expressions. That stringly-typed cost is paid back by
 * PermissionsNamedByOperationsExistTest, which fails the suite if an operation requires a
 * name no module declares.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final readonly class RequiresPermission
{
    /**
     * The `extraProperties` key an operation carries its requirement under.
     */
    public const string KEY = '_ajajaj_requires_permission';

    public function __construct(
        public string $permission,
    ) {}
}
