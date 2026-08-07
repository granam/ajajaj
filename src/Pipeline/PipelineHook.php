<?php

declare(strict_types=1);

namespace Ajajaj\Pipeline;

/**
 * A listener on one pipeline stage.
 *
 * Deliberately *not* Symfony's EventDispatcher. Two reasons, both from docs/:
 *
 *  - ordering here is relative (`after`/`before` a named listener), resolved by
 *    topological sort at compile time — Symfony offers only numeric priority, which
 *    docs/listener-ordering.md rejects;
 *  - every hook declares whether it is deterministic, which is what lets a response be
 *    known cacheable *before* it is computed (docs/determinism-and-activation.md).
 *
 * Hooks mutate the context in place and return nothing. A hook that returned a new context
 * would make ordering observable in a second way — through what each listener happened to
 * copy — and that is precisely the class of bug this design exists to avoid.
 */
interface PipelineHook
{
    public function stage(): PipelineStage;

    /**
     * A stable identifier other hooks can order themselves against. Not the class name:
     * a plugin decorating this hook keeps the name, so constraints pointing at it survive
     * the decoration.
     */
    public function name(): string;

    /**
     * Names of hooks this one must run after. Unknown names are ignored — a constraint
     * against a plugin that is not installed is not an error.
     *
     * @return list<string>
     */
    public function after(): array;

    /**
     * @return list<string>
     */
    public function before(): array;

    /**
     * Whether this hook produces the same result given the same context, always.
     *
     * A hook reading the clock, a session, or a remote service is not deterministic, and
     * its presence makes the whole response uncacheable. Declaring true while doing any of
     * those is the one lie this system cannot detect — hence the name of the method rather
     * than a config flag.
     */
    public function isDeterministic(): bool;

    public function handle(PipelineContext $context): void;
}
