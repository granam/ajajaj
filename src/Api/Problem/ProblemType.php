<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

/** The published names of one kind of error: the end of its `type` URI, and its `title`. */
readonly class ProblemType
{
    public function __construct(
        public string $slug,
        public string $title,
    ) {}
}
