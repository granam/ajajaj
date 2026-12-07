<?php

declare(strict_types=1);

namespace Ajajaj\Api\RateLimit\Exceptions;

/**
 * Never reaches a client: the listener lets the request through instead (see
 * docs/implementation/rate-limit.md).
 */
class RateLimiterUnavailable extends \RuntimeException {}
