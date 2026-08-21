<?php

declare(strict_types=1);

namespace Ajajaj\Api;

/**
 * Content negotiation applies to every route by default, which is the point of doing it in one
 * listener: an endpoint added tomorrow inherits the behaviour without its author knowing the
 * listener exists. A route that must *not* inherit it therefore has to say so — and it says it
 * on itself, in `defaults`, next to the docblock explaining why.
 *
 * A list of exempt route names inside the listener was the alternative, and is worse in the way
 * that matters: it puts the claim a long way from the code making it, and rots silently the
 * first time a route is renamed — nothing fails, the route just starts being negotiated again.
 *
 * `/health` is the case this exists for. Its consumers are Docker healthchecks, Kubernetes
 * probes and load balancers — infrastructure that cannot negotiate a media type and must not
 * begin failing because the API gained a version. A probe sending `Accept: text/csv` should get
 * its liveness answer, not a 406 that marks the container unhealthy.
 */
final class UnversionedRoute
{
    /**
     * Written into a route's `defaults`, from where Symfony copies it into the request
     * attributes the listener reads.
     */
    public const string DEFAULT = '_ajajaj_unversioned';
}
