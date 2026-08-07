<?php

declare(strict_types=1);

namespace Ajajaj\Pipeline;

/**
 * Decides, at runtime, whether a compiled hook actually runs.
 *
 * The whole hook graph is compiled once — every plugin's hooks, installed or not, ordered
 * and validated at container-compile time. Activation is then a lookup per request
 * (docs/determinism-and-activation.md). That split is deliberate: compiling on activation
 * change would mean a container rebuild every time an admin toggles a plugin, and
 * discovering an ordering cycle at that moment rather than at deploy.
 */
interface HookActivation
{
    public function isActive(PipelineHook $hook): bool;
}
