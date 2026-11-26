<?php

declare(strict_types=1);

namespace Ajajaj\Pipeline;

/**
 * Every compiled hook runs.
 *
 * The honest implementation until plugins exist: there is no plugin registry to consult
 * yet, so anything else here would be a guess dressed as a policy. Replaced by a
 * registry-backed implementation when the plugin mechanism lands; the seam is the point.
 */
class AlwaysActiveHookActivation implements HookActivation
{
    public function isActive(PipelineHook $hook): bool
    {
        return true;
    }
}
