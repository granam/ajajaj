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

    public function priority(): int
    {
        return match ($this) {
            self::Router => 32,
            self::Locale => 16,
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
        };
    }

    public function event(): string
    {
        return match ($this) {
            self::Router, self::Locale => 'kernel.request',
        };
    }
}
