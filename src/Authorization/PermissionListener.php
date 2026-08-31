<?php

declare(strict_types=1);

namespace Ajajaj\Authorization;

use Ajajaj\Authorization\Api\Exception\PermissionDenied;
use Ajajaj\Authorization\Permission\PermissionVocabulary;
use Ajajaj\Authorization\Viewer\ViewerResolver;
use Ajajaj\Identity\Api\Exception\AuthenticationRequired;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Enforces what an operation declared it requires, before any provider or processor runs.
 *
 * A listener rather than a check inside each processor, for the reason ContentNegotiationListener
 * gives about negotiation: an endpoint added tomorrow inherits the behaviour without its author
 * knowing this class exists. A per-processor check is one somebody eventually forgets, and a
 * forgotten authorization check is an open endpoint that looks finished.
 *
 * **The requirement is read from the operation, never from the path.** Expressing it as
 * `access_control` patterns in security.yaml would put the policy in a regex a route rename
 * cannot update, and would name roles rather than permissions — the two things docs/auth.md
 * refuses.
 *
 * **A name no module declared throws, rather than denying.** An undeclared permission means the
 * operation is misconfigured, and denying would be a plausible-looking 403 that hides it: the
 * endpoint would appear to work, refusing everyone including the people who should be allowed,
 * with nothing pointing at the cause. The suite catches this before it can ship
 * (PermissionsNamedByOperationsExistTest); this is the runtime backstop for a plugin's
 * operation that the suite never saw.
 */
final readonly class PermissionListener
{
    public function __construct(
        private ViewerResolver $viewerResolver,
        private PermissionVocabulary $vocabulary,
        private ResourceMetadataCollectionFactoryInterface $resourceMetadata,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $operation = $this->operationOf($event->getRequest());

        if ($operation === null) {
            return;
        }

        $required = $operation->getExtraProperties()[RequiresPermission::KEY] ?? null;

        // An operation that declares nothing requires nothing. That is what keeps the
        // catalogue's reads public without listing them anywhere: absence is the default, and
        // a public endpoint is one nobody wrote a requirement on.
        if ($required === null) {
            return;
        }

        if (!\is_string($required)) {
            throw new \LogicException(\sprintf(
                'Operation "%s" carries a "%s" extra property that is not a string. It must be a '
                . 'permission name, as module.resource:operation.',
                $operation->getName() ?? $operation->getUriTemplate() ?? $operation::class,
                RequiresPermission::KEY,
            ));
        }

        $permission = $this->vocabulary->named($required);
        $viewer = $this->viewerResolver->resolve();

        if ($viewer->may($permission)) {
            return;
        }

        // 401 when there is nobody to refuse, 403 when there is. The distinction is the
        // client's whole decision — whether sending a credential could help — and answering
        // 403 to an anonymous request would tell it to give up on an operation it has simply
        // not authenticated for.
        throw $viewer->isAuthenticated()
            ? new PermissionDenied($required)
            : new AuthenticationRequired();
    }

    /**
     * The operation this request routes to, built from the route's own defaults.
     *
     * **Not read from the `_api_operation` request attribute**, which is the obvious way and
     * is empty here: API Platform resolves that attribute inside its controller, long after
     * kernel.request, so a listener reading it sees null on every request and silently
     * authorizes nothing. That failure is invisible from the outside — every endpoint answers
     * exactly as it did before the listener existed — which is why this reads the two
     * attributes the router *does* set (`_api_resource_class`, `_api_operation_name`) and
     * resolves the operation itself, the same way ApiPlatform's own IriConverter does.
     *
     * Authorizing before the controller is the point: a request that will be refused must not
     * first have its body deserialized, its fields validated or its product fetched. Otherwise
     * an unauthenticated caller learns which fields exist from the 422 it gets instead of a 401.
     */
    private function operationOf(Request $request): ?HttpOperation
    {
        $resourceClass = $request->attributes->get('_api_resource_class');
        $operationName = $request->attributes->get('_api_operation_name');

        if (!\is_string($resourceClass) || !\is_string($operationName)) {
            return null;
        }

        $operation = $this->resourceMetadata->create($resourceClass)->getOperation($operationName);

        return $operation instanceof HttpOperation ? $operation : null;
    }
}
