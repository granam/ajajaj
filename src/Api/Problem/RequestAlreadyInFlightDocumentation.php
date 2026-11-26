<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\Api\Idempotency\Exceptions\RequestAlreadyInFlight;

/**
 * Lives in core rather than in a module, because idempotency is the API's own concern in
 * exactly the way versioning and content negotiation are: the header is HTTP's vocabulary,
 * every write endpoint inherits the behaviour, and naming a domain concept here would put a
 * module's word into a file every module shares.
 */
readonly class RequestAlreadyInFlightDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return RequestAlreadyInFlight::class;
    }

    public function metadataProperties(): array
    {
        // Nothing beyond the core vocabulary: `given.header` and `given.value` already say
        // which key is held, and there is no rule the value broke, so an `expected` half
        // would describe a failure that did not happen.
        return [];
    }

    public function description(): string
    {
        return 'Another request carrying the same Idempotency-Key is still being processed. '
            . 'Retry shortly: the original request will answer, and the retry replays it.';
    }
}
