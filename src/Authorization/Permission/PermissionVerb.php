<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Permission;

/**
 * What may be done to a resource.
 *
 * Three verbs, because the survey found six of seven cores naming permissions
 * `resource:operation` over a small closed set — Shopware `order:read`, Medusa
 * `product:read`, WooCommerce `edit_products`. A vocabulary generated from resource ×
 * verb can only stay consistent if the verb side is closed, so this is an enum while
 * {@see Permission} is not.
 *
 * **`*` is deliberately not a case here.** A wildcard is not a fourth verb, it is the
 * absence of narrowing, and modelling it as a case would make every exhaustive `match`
 * over this enum have to decide what "do the wildcard to it" means. It lives on
 * {@see Permission} instead, where it is one of the two things a component can be.
 *
 * Deliberately absent, and additive when they arrive: `approve`, `export`, `impersonate`.
 * Adding one widens every resource's generated set at once, which is the point of
 * generating rather than hand-writing them — Vendure's coarse/fine overlap (`ReadCatalog`
 * *and* `ReadProduct`) is what happens when they are invented per resource, and forgetting
 * one there silently over- or under-restricts.
 */
enum PermissionVerb: string
{
    case Read = 'read';
    case Write = 'write';
    case Delete = 'delete';
}
