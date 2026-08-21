<?php

declare(strict_types=1);

namespace Ajajaj\Api\QueryParameter;

/**
 * The identifier a declaration and a provider agree on, and the OpenAPI path it publishes to.
 *
 * A parameter is declared *for an operation*, because the same name means different things
 * per route and most mean nothing on more than one: `limit` is meaningless on a single
 * product, and offering it in that endpoint's `expected.allowed` would send a client
 * correcting a typo towards a name that endpoint also refuses.
 *
 * Backed by the operation's URI template rather than an invented label, so the registry can
 * publish a declaration into the right path without a second mapping to keep in step — the
 * lookup table this project refuses elsewhere. It is also what a declaring module already
 * knows: a plugin adding a parameter knows which URL it is adding it to.
 */
enum OperationName: string
{
    case ProductCollection = '/products';
    case Product = '/products/{code}';
}
