<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Permission\Exceptions;

/**
 * Two modules declared one permission name.
 *
 * Thrown while the container compiles, so the build stops with both declaring classes
 * named — the failure a developer can act on, rather than a request answered by whichever
 * declaration happened to be registered last.
 *
 * **Resolved by renaming, deliberately, rather than by precedence.** Last-wins would make a
 * permission's meaning depend on service registration order; first-wins would ignore a
 * plugin's declaration while still accepting the name, so the plugin's own checks would
 * pass against another module's permission. Both turn a visible build failure into a wrong
 * answer at runtime, and a wrong answer here is an authorization decision.
 *
 * The `module.` prefix is what makes collisions rare enough for refusal to be reasonable:
 * two modules naming a resource `product` do not collide, because their module words differ.
 * A genuine collision therefore means two modules claiming the same *module* word, which is
 * a thing to settle rather than to resolve automatically.
 */
class PermissionDeclaredTwice extends \LogicException
{
    public function __construct(string $name, string $declaredBy, string $alreadyDeclaredBy)
    {
        parent::__construct(\sprintf(
            'The permission "%s" is declared by both %s and %s. A permission name means one '
            . 'thing, so rename one of them rather than letting registration order decide which '
            . 'declaration wins — the loser would still have its name accepted, and would then '
            . 'be checking against the other module\'s permission.',
            $name,
            $alreadyDeclaredBy,
            $declaredBy,
        ));
    }
}
