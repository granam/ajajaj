<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

/**
 * One error kind, in the shape RFC 9457 publishes.
 *
 * `type` is the identity a client branches on, and it is the reason this exists: with every
 * error published as `about:blank`, the only way to distinguish "unknown sort field" from
 * "malformed cursor" is to string-match `detail` — which breaks the moment a message is
 * improved, silently, in the client rather than here.
 *
 * The type is stored as a *slug*, not a full URI. The base URL differs per deployment
 * (localhost, ajajaj.drdplus.info, a downstream shop's own domain) and baking it into every
 * throw site would make every exception carry deployment configuration.
 */
final readonly class ApiProblem
{
    /**
     * @param string               $type     slug, e.g. 'unknown-sort-field'
     * @param string               $title    short, human-readable, and *stable* — a client may
     *                                       display it, so it must not vary with the instance
     * @param ProblemMetadata|null $metadata the machine-readable circumstances of this problem —
     *                                       what a client would otherwise parse out of prose
     */
    public function __construct(
        public string $type,
        public string $title,
        public int $status,
        public ?ProblemMetadata $metadata = null,
    ) {
    }
}
