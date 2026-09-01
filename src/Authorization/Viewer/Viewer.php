<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Viewer;

use Ajajaj\Authorization\Permission\Permission;
use Symfony\Component\Uid\Uuid;

/**
 * Who is asking, and what they are allowed to do — already flattened.
 *
 * **A value object, deliberately not a service.** Under worker mode the kernel is resident,
 * so a service that could be asked "who is the current user" is a property holding one
 * request's identity into the next one — a different customer's request, answered with the
 * previous customer's entitlements, raising no error. Passing the viewer as a value couples
 * nothing and cannot outlive the request that built it.
 *
 * The permission set is flattened once, where the viewer is built, rather than walked per
 * check: a role's permissions are a database round trip, and a page checking several
 * permissions would otherwise pay it several times. Spree rebuilds every granted set's rules
 * on every request and Saleor memoizes per instance only; both pay a cost that scales with
 * how much a user is allowed to do (docs/auth.md).
 *
 * **Anonymous is a viewer, not the absence of one.** Every read carries one, so a cache key
 * varies by viewer always rather than only when authenticated — see {@see cacheKeyPart()}.
 */
final readonly class Viewer
{
    /**
     * @param list<Permission> $permissions already flattened from every role assignment
     * @param list<string>     $scopes      where those permissions apply; empty is unrestricted
     */
    private function __construct(
        public ?Uuid $userId,
        private array $permissions,
        public array $scopes,
    ) {}

    /**
     * @param list<Permission> $permissions
     * @param list<string>     $scopes
     */
    public static function authenticated(Uuid $userId, array $permissions, array $scopes = []): self
    {
        return new self($userId, $permissions, $scopes);
    }

    /**
     * Nobody in particular — a shopper browsing the catalogue, which is most requests.
     *
     * Holds no permissions rather than a special "public" one: what anonymous callers may
     * reach is decided by an endpoint requiring nothing, not by granting everyone a
     * permission that would then have to be excluded from every real check.
     */
    public static function anonymous(): self
    {
        return new self(null, [], []);
    }

    public function isAuthenticated(): bool
    {
        return $this->userId !== null;
    }

    /**
     * Whether this viewer may do what `$required` names.
     *
     * The entire authorization decision, and it is a fold over held permissions with no
     * branch for super-admin: `*:*` answers true because it satisfies the requirement
     * structurally, exactly as a narrower grant would.
     */
    public function may(Permission $required): bool
    {
        foreach ($this->permissions as $held) {
            if ($held->satisfies($required)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function permissionNames(): array
    {
        return \array_map(static fn(Permission $permission): string => $permission->name(), $this->permissions);
    }

    /**
     * What this viewer contributes to a cache key.
     *
     * **Nothing consumes this yet**, and saying so matters: there is no response cache in the
     * project at all (`docs/determinism-and-activation.md` still lists where one would live as
     * open), so the reasoning below is a contract for whoever builds one rather than a property
     * anything currently enforces. It lives here because the decision it records is easy to get
     * wrong once and hard to notice afterwards.
     *
     * **Anonymous contributes a literal, never nothing.** The cheaper design varies the key
     * by viewer only when authenticated, and is correct exactly as long as no hook varies an
     * anonymous response — but a plugin narrowing the catalogue for a customer group is the
     * documented motivating example for Build-stage hooks, so that assumption is one the
     * pipeline exists to break. A value that happens to be constant today cannot rot; a
     * branch would. It costs nothing either way, because every anonymous request shares the
     * literal and the cache does not fragment.
     *
     * The permission set is part of it, not just the user id: two administrators with
     * different roles may see different catalogues, and keying on identity alone would serve
     * one of them the other's response. Hashed because a key is not a place to publish
     * someone's entitlements, and because the list is unbounded.
     */
    public function cacheKeyPart(): string
    {
        if ($this->userId === null) {
            return 'anonymous';
        }

        // Both sorted, and with SORT_STRING rather than the default: entitlements and scopes
        // are sets, so the order a query happened to return them in must not change the key.
        // SORT_REGULAR would also leave two numeric-looking values that compare equal in
        // input order, which is the same instability the pipeline key had to fix one level up.
        // Scopes were previously not sorted at all, so a viewer holding ['cz','pl'] and one
        // holding ['pl','cz'] were the same viewer with two keys.
        $entitlements = $this->permissionNames();
        \sort($entitlements, \SORT_STRING);

        $scopes = $this->scopes;
        \sort($scopes, \SORT_STRING);

        // The two lists carry their own labels rather than being concatenated into one, so a
        // scope can never occupy the position a permission would have held. They do not
        // collide today — permissions happen to sort ahead of the scopes anyone would write —
        // and depending on that accident is what the labels remove.
        return $this->userId->toRfc4122() . ':' . \substr(\hash('xxh128', \implode('', [
            'permissions:',
            \implode(',', $entitlements),
            '|scopes:',
            \implode(',', $scopes),
        ])), 0, 16);
    }
}
