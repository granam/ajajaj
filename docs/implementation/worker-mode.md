# Worker mode

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing a service that holds state, or the compiler pass that checks it.**

## Worker mode is not optional context

Production runs FrankenPHP in worker mode: **the kernel boots once and stays resident**. Anything
holding per-request state in a static or a long-lived service leaks into the next request — a
different customer's request. Listeners and services are stateless; state travels in the objects
passed through them.

This is the constraint most easily forgotten and the most expensive to discover in production.

**Avoiding `static` is not what scopes a value to a request — the service's lifetime is.** A
shared service is one instance for the life of the worker, so a cache on an instance property has
exactly the lifetime a `static` would; the two differ only in how many workers hold a copy. A
service that memoises anything read from the **database** therefore implements
`Symfony\Contracts\Service\ResetInterface` and nulls the cache in `reset()`: `autoconfigure`
adds the `kernel.reset` tag, and `Kernel::handle()` marks services dirty so the next `boot()`
clears them — which is what makes "loaded once per request" true as written.

`LocaleChainTranslationResolver` is where this was found, and the shape of the failure is why it
took so long: its lookup ends in `?? null`, so a locale missing from a stale table lost its parent
hop **silently** and fell through to the shop default. A well-formed 200 in the wrong language,
varying by which worker answered and how long ago it booted. Nothing errors, and no environment
that runs assertions can see it — worker mode is prod-only, and dev and tests both get a fresh
kernel per request.

**Memoising a property of a *class* needs no reset**, and that distinction is the whole test:
`ContentNegotiationListener`'s resource-class lookup and `OrderedPipeline`'s resolved hook order
are both derived from the compiled container, so the same input always yields the same answer and
nothing of one request's can reach the next. Ask what the cached value is a fact *about* — the
request, or the build.

### The rule is enforced at compile time, not left to reviewers

`WorkerStateGuardPass` refuses mutable state that could outlive its request: an instance
property of a **shared** service, unless the service is `readonly`, or implements `ResetInterface`
and is tagged `kernel.reset`, and a **static** property of any concrete class the container
registers. A parent's properties count, `private` ones included. `#[SafeToKeepBetweenRequests]` exempts one property or, on a
class, all of it. `AjajajStateGuardBundle` runs the check at `TYPE_BEFORE_REMOVING`, so it sees the
container a deployment actually gets. Verified by reverting the locale-cache fix: the build fails
and names the service, so the defect that prompted all of this could not ship again.

**It checks the project's own code:** anything under `Ajajaj\`, plus any class file outside
`vendor/`, so a shop's services are covered whatever their namespace, with nothing to set up. A
library's classes, and the properties they declare under a project's class, are left out. The
`ajajaj_state_guard` configuration brings code in, such as a plugin installed under `vendor/`, or
takes it out, by directory, namespace, class or property. The rules, which one wins and what the
guard cannot see are in [worker-state-guard.md](../worker-state-guard.md).

Prefer `readonly` over the interface. PHP then enforces it at every call site rather than a check
doing it here, and it is why most of `src/` is already safe.

`#[SafeToKeepBetweenRequests]` says the same on a property and on a class: the developer decided
that any following request can safely reuse what is kept. That does not make a class stateless. The
check takes the mark at its word, so what is held must be safe for the next customer's request to
read. It takes an optional `because: '…'`. On a class it also covers properties added later.

**A class flag is not inherited in silence.** This core is meant to be extended. Refusing a shop's
subclass over its parent's cache would punish it for extending, and handing the flag down unasked
would cover state its author never decided about. So every class below a safe one says
`#[SafeToKeepBetweenRequests]` or `#[NotSafeToKeepBetweenRequests]` for itself, and the build fails
until it does. Not safe checks its own state and what it inherits and can change. What a safe
parent keeps `private` stays safe, since the child has no access to it. The rules are in
[worker-state-guard.md](../worker-state-guard.md).

**Instance properties are checked only on shared services**, and only ones something can actually
reach. Autowiring registers every class under the PSR-4 root as a candidate definition, so entities
and DTOs sit in the container without ever being fetched from it; reporting an entity's own fields
as worker state would make the rule absurd and train people to annotate their way past it. A static
property belongs to the class, so neither condition applies to it. A service the kernel resets
passes whole, statics included, so its `reset()` has to clear those too, and it runs only on an
instance that was built.

### Tests do not reboot the kernel between requests

`WorkerModeWebTestCase` calls `disableReboot()`, so one kernel, container and service instance
answer every request in a test — as production does. `KernelBrowser` reboots per request by
default, which hands out a fresh container each time and is precisely the environmental difference
that hid the locale-cache defect.

**A test that genuinely needs a cold kernel calls `enableReboot()` on its client and says why.**
That is the escape hatch, and it is the thing to reach for when a test starts failing in a way
that looks like leakage between its own requests — the assertion may be relying on a fresh boot
rather than testing one.

**What this does *not* do is find such bugs on its own**, and the distinction is worth keeping
straight because the switch looks like a guarantee. Catching one needs a second request that
observes state changed after the first, and this suite is shaped one-request-per-test. Measured,
not assumed: with the reboot disabled globally *and* the locale-cache defect reintroduced, all 517
other tests still passed. The guarantee comes from the compiler pass; the reboot setting removes
the environmental difference that would otherwise mask what a test like
`LocaleChainSurvivesWorkerReuseTest` proves.
