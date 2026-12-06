<?php

declare(strict_types=1);

namespace Ajajaj\Api;

/**
 * Media types one of our own routes serves beyond the resource formats, written into its
 * `defaults` like `UnversionedRoute`, so the claim sits on the route and a rename cannot revoke it.
 *
 * `ContentNegotiationListener` adds them to the list both halves of negotiation read: they waive
 * a version the client also named, and they are a format the route may be asked for.
 */
class AlsoServedMediaTypes
{
    public const string DEFAULT = '_ajajaj_also_served';
}
