<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Viewer;

use Ajajaj\Identity\Entity\RoleAssignment;
use Ajajaj\Identity\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Builds the viewer from Symfony's security token.
 *
 * **Roles are resolved here, per request, and never read from the credential.** Medusa reads
 * them from the JWT's `app_metadata.roles`, so revoking a role does nothing until the token
 * expires; taking them from the database means a revocation is effective on the next request
 * (docs/auth.md).
 *
 * The flattening walks assignments once and produces a {@see Viewer} that answers every later
 * check from memory. It is *not* cached across requests: a per-session cache is the documented
 * next step, and doing it in a resident kernel without a request-scoped store is how one
 * customer's entitlements answer another customer's request.
 *
 * A token with no user, or a user this application does not recognise, yields the anonymous
 * viewer rather than throwing. Refusal is the endpoint's decision — an anonymous viewer simply
 * satisfies nothing — and throwing here would turn every public catalogue read into a 500 the
 * moment a client sent a stale credential.
 */
final readonly class TokenStorageViewerResolver implements ViewerResolver
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private EntityManagerInterface $entityManager,
    ) {}

    public function resolve(): Viewer
    {
        $user = $this->tokenStorage->getToken()?->getUser();

        if (!$user instanceof User) {
            return Viewer::anonymous();
        }

        $userId = $user->getId();

        if ($userId === null) {
            // Only reachable for a User never flushed, which an authenticated request cannot
            // produce. Anonymous rather than an exception, because a viewer with no identity
            // cannot be keyed for a cache and must not be granted anything.
            return Viewer::anonymous();
        }

        $permissions = [];
        $scopes = [];

        foreach ($this->assignmentsOf($user) as $assignment) {
            foreach ($assignment->getRole()->permissions() as $permission) {
                $permissions[$permission->name()] = $permission;
            }

            $scope = $assignment->getScope();

            if ($scope !== null) {
                $scopes[$scope] = $scope;
            }
        }

        return Viewer::authenticated($userId, \array_values($permissions), \array_values($scopes));
    }

    /**
     * The assignments and their roles in one query.
     *
     * Walking `$user->getRoleAssignments()` is correct and costs one query for the collection
     * plus one per assignment to load its role — negligible at one role, and on the hot path of
     * every authorized request. Since {@see Viewer} criticises Spree and Saleor for a cost that
     * scales with how much a user is allowed to do, this should not have the same shape.
     *
     * @return list<RoleAssignment>
     */
    private function assignmentsOf(User $user): array
    {
        return $this->entityManager
            ->createQueryBuilder()
            ->select('assignment', 'role')
            ->from(RoleAssignment::class, 'assignment')
            ->join('assignment.role', 'role')
            ->where('assignment.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();
    }
}
