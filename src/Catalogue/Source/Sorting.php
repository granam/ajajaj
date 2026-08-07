<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Source;

final readonly class Sorting
{
    public function __construct(
        public string $field,
        public SortDirection $direction = SortDirection::Ascending,
    ) {
    }
}
