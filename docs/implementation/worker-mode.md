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

`StatelessResidentServicesPass` refuses any **shared** service holding a mutable property unless
it is `readonly`, implements `ResetInterface`, or carries `#[StatelessService(because: '…')]`. It
runs at `TYPE_BEFORE_REMOVING`, so it sees the container a deployment actually gets. It checks only
classes under `Ajajaj\`, so a plugin in another namespace is not covered. It also misses static
properties, those declared outside `Ajajaj\`, and a parent class's `private` ones. Verified by
reverting the locale-cache fix: the build fails and names the service, so the defect that
prompted all of this could not ship again.

Prefer `readonly` over the interface. PHP then enforces it at every call site rather than a check
doing it here, and it is why most of `src/` is already safe. `#[StatelessService]` costs a written
reason on purpose — there are two, and whoever adds a third should have to argue for it.

**Only shared services are checked**, and only ones something can actually reach. Autowiring
registers every class under the PSR-4 root as a candidate definition, so entities and DTOs sit in
the container without ever being fetched from it; reporting an entity's own fields as worker state
would make the rule absurd and train people to annotate their way past it.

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
