<?php

declare(strict_types=1);

namespace Ajajaj\Ordering;

/**
 * A named thing that orders itself against other names rather than by a number.
 *
 * The vocabulary docs/listener-ordering.md argues for, lifted off PipelineHook so a second
 * mechanism ordering named things does not grow a second topological sort beside it. A
 * second sort is a second place to get cycle detection wrong, which is the specific failure
 * that document takes from Vendure.
 *
 * Implemented by a small adapter at each call site rather than by the domain object itself:
 * a decorator is a service definition, which cannot implement a PHP interface, and a hook
 * already publishes these three methods among several others.
 */
interface RelativelyOrdered
{
    /**
     * A stable identifier others order themselves against. Not the class name: the name is
     * the contract, and renaming a class must not silently break someone else's constraint.
     */
    public function name(): string;

    /**
     * @return list<string>
     */
    public function after(): array;

    /**
     * @return list<string>
     */
    public function before(): array;

    /**
     * How to point a reader at this one when ordering fails.
     *
     * A separate method because the two mechanisms identify their members differently and
     * neither identifier fits the other: a hook is a class, a decorator is a service id, and
     * a resolver shared between them cannot pick one. It is only ever read into an exception
     * message, so it may say whatever locates the thing fastest.
     */
    public function describe(): string;
}
