<?php

declare(strict_types=1);

namespace Ajajaj\Pipeline\Exceptions;

/**
 * Render reshapes the DTOs a page is made of; it does not decide which products are on it.
 * Narrowing belongs at Resolve or Build, where `Criteria` is the seam and the source
 * computes the cursor and the total against the set the client will actually be shown.
 *
 * A `LogicException` rather than a published API problem, because there is no request a
 * client could have sent to avoid it and nothing it could do differently: the offending
 * plugin is installed on the server. The same call ResolvingProjector makes for a resolver
 * that skipped a variant it was handed.
 */
class RenderChangedPageMembership extends \LogicException
{
    public static function from(string $hookName, int $handedIn, int $leftBehind): self
    {
        return new self(\sprintf(
            'The Render hook "%s" changed the page from %d resource(s) to %d. Render may reshape '
            . 'each resource but not the membership of the page: `next` and `total` are computed '
            . 'before it runs, so a page it grows or shrinks is described by a cursor and a total '
            . 'belonging to a different set — and a client following that cursor silently skips '
            . 'whatever was removed. Narrow at Resolve or Build instead, where Criteria is the seam.',
            $hookName,
            $handedIn,
            $leftBehind,
        ));
    }
}
