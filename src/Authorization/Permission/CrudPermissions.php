<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Permission;

/**
 * Every permission one resource has, generated rather than written out.
 *
 * Vendure's `CrudPermissionDefinition`, and the reason `docs/auth.md` asks for generation:
 * a vocabulary hand-invented per resource drifts in naming, and Vendure's own coarse/fine
 * overlap shows what that costs — it has both `ReadCatalog` and `ReadProduct`, so every
 * resolver must remember to accept either, and forgetting one silently over- or
 * under-restricts. One granularity, produced by one function, cannot disagree with itself.
 *
 * The payoff arrives when a verb is added: `approve` becomes available for every resource
 * at once, rather than for the resources whoever added it remembered to revisit.
 */
final readonly class CrudPermissions
{
    /**
     * @return list<Permission> one per verb, in the order the verbs are declared
     */
    public static function for(string $module, string $resource): array
    {
        return \array_map(
            static fn(PermissionVerb $verb): Permission => Permission::of($module, $resource, $verb),
            PermissionVerb::cases(),
        );
    }

    /**
     * The same, for several resources of one module.
     *
     * @param list<string> $resources
     *
     * @return list<Permission>
     */
    public static function forAll(string $module, array $resources): array
    {
        return \array_merge(...\array_map(
            static fn(string $resource): array => self::for($module, $resource),
            $resources,
        ));
    }
}
