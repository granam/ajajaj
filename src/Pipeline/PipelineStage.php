<?php

declare(strict_types=1);

namespace Ajajaj\Pipeline;

/**
 * The four points at which a read request can be observed and changed.
 *
 * Named rather than numbered so that a listener declares *where* it acts, and so that
 * adding a stage later does not renumber anything. Order is the declaration order here.
 */
enum PipelineStage: string
{
    /** The request has been understood. Criteria exist but nothing has been queried. */
    case Resolve = 'resolve';
    /** Criteria are final and about to be handed to a source. Last chance to narrow. */
    case Build = 'build';
    /** The source has answered. Identifiers are known; entities are not yet loaded. */
    case Fetch = 'fetch';
    /**
     * DTOs are assembled and about to be serialised.
     *
     * Reshape each resource freely; do not add or remove any. The cursor and the total are
     * computed before this stage, so a hook that changes the page's membership makes them
     * describe a different set — and a client following that cursor silently skips whatever
     * was removed. Narrow at Resolve or Build instead. Enforced by OrderedPipeline.
     */
    case Render = 'render';
}
