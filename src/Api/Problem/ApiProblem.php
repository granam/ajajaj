<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

/**
 * What one raised error says about itself.
 *
 * Its `type` and `title` are deliberately absent: they are the public contract, held in each
 * module's {@see DeclaresProblemTypes} so that renaming an exception cannot change them.
 */
readonly class ApiProblem
{
    /**
     * @param ProblemMetadata|null $metadata the machine-readable circumstances of this problem —
     *                                       what a client would otherwise parse out of prose
     */
    public function __construct(
        public int $status,
        public ?ProblemMetadata $metadata = null,
    ) {}
}
