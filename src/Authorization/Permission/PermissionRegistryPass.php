<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Permission;

use Ajajaj\DependencyInjection\CompileTimeDeclarationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Builds the vocabulary once at compile time, so a collision fails the build.
 *
 * The vocabulary would detect a duplicate on its own, but only when something first asked
 * it a question — which in production is a request, against an already-deployed container,
 * and the question being asked is whether someone may write to the catalogue. This pass
 * turns that into a build failure: it constructs every tagged declaration while the
 * container is still being built and lets {@see Exceptions\PermissionDeclaredTwice} escape.
 *
 * Constructing them here is safe because a declaration is a description, not a service with
 * collaborators — it answers from constants. One that needed the container to be built
 * before it could name its own permissions could not be checked before the container is
 * built, which is a reason to keep declarations inert rather than a reason to defer the check.
 */
class PermissionRegistryPass extends CompileTimeDeclarationPass
{
    public const string TAG = 'ajajaj.authorization.permission_declaration';

    public function process(ContainerBuilder $container): void
    {
        // Constructing it is the check: a duplicate throws here, while the container is
        // being compiled, and the build stops with both declaring classes named.
        new PermissionRegistry($this->declarations($container, self::TAG, DeclaresPermissions::class));
    }

    protected function whereDeclarationStateBelongs(): string
    {
        return 'the permissions it returns';
    }
}
