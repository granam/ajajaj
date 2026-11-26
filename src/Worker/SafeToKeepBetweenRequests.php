<?php

declare(strict_types=1);

namespace Ajajaj\Worker;

/**
 * Marks one property, static or not, that is safe to leave unreset between requests.
 *
 * `StatelessResidentServicesPass` takes the mark at its word, so whatever the property still
 * holds from one request must be safe for the next one, another customer's, to read.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
class SafeToKeepBetweenRequests {}
