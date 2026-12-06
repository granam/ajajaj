<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\VersionSupport\Fixture;

use Ajajaj\Api\VersionSupport\DeclaresApiVersions;

/** What the version-declaration tag collected, so a test can see who takes part. */
readonly class CollectedVersionDeclarations
{
    /**
     * @param iterable<DeclaresApiVersions> $declarations
     */
    public function __construct(
        private iterable $declarations,
    ) {}

    /**
     * @return list<class-string<DeclaresApiVersions>>
     */
    public function classes(): array
    {
        $classes = [];

        foreach ($this->declarations as $declaration) {
            $classes[] = $declaration::class;
        }

        return $classes;
    }
}
