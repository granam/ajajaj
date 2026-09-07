<?php

declare(strict_types=1);

namespace Ajajaj\Ordering;

/**
 * A name for a listener we do not own, so ours can be ordered against it.
 *
 * Relative ordering addresses names, and a framework listener has none in our vocabulary —
 * `RouterListener` is a class at priority 32 and nothing more. Without anchors the one real
 * cross-vendor constraint in this project could not be written down at all:
 * ContentNegotiationListener reads route attributes, so it must run after the router, and it
 * did so only because the default priority happened to be lower.
 *
 * An anchor is therefore a *translation*, not a new mechanism: it gives a vendor listener a
 * name, and says which number that name stands for. What makes it safe is that the number is
 * checkable — ListenerAnchorsMatchDispatcherTest asserts every anchor against the running
 * dispatcher, so a framework upgrade that moves a listener fails a test instead of silently
 * reordering ours around it.
 *
 * The alternative was letting a listener state a raw priority when it needs to sit against a
 * vendor one. That is still possible for a shop building on this core — see
 * OrderedListenerPass — but core does not use it, because a number in our own config is the
 * thing docs/listener-ordering.md exists to remove, and "except when it is awkward" is how it
 * comes back.
 */
enum ListenerAnchor: string
{
    /**
     * Symfony's RouterListener, which resolves the route and populates request attributes.
     * Anything reading `_route` or a route default has to run after it.
     */
    case Router = 'router';

    /**
     * Symfony's LocaleListener, which sets the request locale from `_locale`. It runs *after*
     * the router, so anything that must see a locale already resolved sits below it — and
     * anything that must influence what it reads sits above.
     */
    case Locale = 'locale';

    /**
     * Symfony's firewall, which authenticates the request and populates the token storage.
     * Anything asking who is making the request has to run after it, or it reads an empty
     * storage and concludes nobody is — which for an authorization listener means refusing
     * every authenticated request.
     */
    case Firewall = 'firewall';

    public function priority(): int
    {
        return match ($this) {
            self::Router => 32,
            self::Locale => 16,
            self::Firewall => 8,
        };
    }

    /**
     * The listener this names, as `Class::method`, so the test asserting anchors against the
     * real dispatcher knows what it is looking for.
     */
    public function callable(): string
    {
        return match ($this) {
            self::Router => 'Symfony\Component\HttpKernel\EventListener\RouterListener::onKernelRequest',
            self::Locale => 'Symfony\Component\HttpKernel\EventListener\LocaleListener::onKernelRequest',
            self::Firewall => 'Symfony\Bundle\SecurityBundle\EventListener\FirewallListener::onKernelRequest',
        };
    }

    /**
     * The class the anchored listener must be an instance of, rather than the exact class.
     *
     * The firewall is why this is not simply `callable()`: the security bundle swaps in
     * `TraceableFirewallListener` when the profiler is on, so dev and test run a subclass of
     * what prod runs. Matching the exact class name would pin the anchor to the debug build
     * and let the prod one go unchecked — the anchor would pass everywhere it is tested and
     * be unverified in the one environment that deploys.
     *
     * @return class-string
     */
    public function listenerClass(): string
    {
        return match ($this) {
            self::Router => \Symfony\Component\HttpKernel\EventListener\RouterListener::class,
            self::Locale => \Symfony\Component\HttpKernel\EventListener\LocaleListener::class,
            self::Firewall => \Symfony\Bundle\SecurityBundle\EventListener\FirewallListener::class,
        };
    }

    /**
     * The method the anchored listener is registered under.
     */
    public function method(): string
    {
        return match ($this) {
            self::Router, self::Locale, self::Firewall => 'onKernelRequest',
        };
    }

    public function event(): string
    {
        return match ($this) {
            self::Router, self::Locale, self::Firewall => 'kernel.request',
        };
    }
}
