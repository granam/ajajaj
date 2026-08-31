<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Permission;

/**
 * Names the permissions one module brings to the vocabulary.
 *
 * **Implementing the interface is the whole registration** — `_instanceof` in services.yaml
 * tags it, so a declaration cannot be written and then silently left out. That matters more
 * here than for the pipeline hooks it copies: a permission nobody declared is refused, so a
 * missing tag would leave an endpoint rejecting the very name its author had just written,
 * pointing the investigation at the endpoint rather than at the tag.
 *
 * The accepted set is the **union** of every module's declarations, which is what makes the
 * mechanism additive: a plugin declaring `wishlist.wishlist:write` widens the vocabulary
 * without touching a core file, and core never holds a central list to keep in step. Two
 * modules claiming one name fail the container build rather than the request — see
 * {@see PermissionVocabularyPass}.
 *
 * Closed rather than open, deliberately: a wildcard *prefix* — "this plugin may declare
 * anything under `wishlist.`" — was considered and refused, because a vocabulary that
 * accepts names it cannot enumerate has stopped being able to publish itself, and
 * publishing it is the point. A permission is a contract with whoever grants it.
 *
 * Declarations are constructed while the container compiles, so an implementation must take
 * no constructor arguments and reach for nothing: it answers from constants.
 */
interface DeclaresPermissions
{
    /**
     * @return list<Permission>
     */
    public function permissions(): array;
}
