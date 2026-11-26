<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Permission;

use Ajajaj\Authorization\Permission\Exception\DuplicatePermission;
use Ajajaj\Authorization\Permission\Exception\UndeclaredPermission;

/**
 * Every permission this application knows, as the union of what its modules declared.
 *
 * The published contract. A role holds names from here, an endpoint requires a name from
 * here, and a name from nowhere is refused — which is the property that lets the vocabulary
 * be documented at all, and the reason {@see DeclaresPermissions} is closed rather than
 * accepting a wildcard prefix.
 *
 * Built once, from a compile-time tagged iterator, and never written to afterwards. Under
 * worker mode the kernel is resident, so a registry that accumulated declarations as
 * requests arrived would answer differently on the second request than the first — and here
 * that difference is an authorization decision.
 *
 * The union is deliberately *not* checked against what anything requires. A vocabulary that
 * shrank must not make an existing role unloadable: roles are data, rows written by people,
 * and a deployment that removed a plugin would otherwise fail to read the roles that
 * mention its permissions instead of merely failing to satisfy them.
 */
readonly class PermissionVocabulary
{
    /** @var array<string, Permission> keyed by name */
    private array $permissions;

    /**
     * @param iterable<DeclaresPermissions> $declarations
     *
     * @throws \Ajajaj\Authorization\Permission\Exception\DuplicatePermission when two modules claim one name
     */
    public function __construct(iterable $declarations = [])
    {
        /** @var array<string, Permission> $permissions */
        $permissions = [];
        /** @var array<string, DeclaresPermissions> $declaredBy */
        $declaredBy = [];

        foreach ($declarations as $declaration) {
            foreach ($declaration->permissions() as $permission) {
                $name = $permission->name();

                // Compared by *instance*, not by class name. A module declaring the same
                // permission twice is one claim made twice rather than two modules
                // disagreeing, so it must not collide — but two anonymous classes from one
                // `new class` expression share a class name, so comparing names would let a
                // genuine collision between two such declarations pass unnoticed. Identity
                // answers the question that is actually being asked: did this name come from
                // somewhere else?
                if (isset($declaredBy[$name]) && $declaredBy[$name] !== $declaration) {
                    throw new DuplicatePermission(
                        $name,
                        $declaration::class,
                        $declaredBy[$name]::class,
                    );
                }

                $permissions[$name] = $permission;
                $declaredBy[$name] = $declaration;
            }
        }

        \ksort($permissions);

        $this->permissions = $permissions;
    }

    public function has(string $name): bool
    {
        return isset($this->permissions[$name]);
    }

    /**
     * @throws \Ajajaj\Authorization\Permission\Exception\UndeclaredPermission
     */
    public function named(string $name): Permission
    {
        return $this->permissions[$name] ?? throw new UndeclaredPermission($name, $this->names());
    }

    /**
     * @return list<Permission>
     */
    public function all(): array
    {
        return \array_values($this->permissions);
    }

    /**
     * @return list<string> sorted, so a published list and an error message agree on order
     */
    public function names(): array
    {
        return \array_keys($this->permissions);
    }
}
