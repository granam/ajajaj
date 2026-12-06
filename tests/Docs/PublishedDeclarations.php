<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Docs;

use Ajajaj\Api\Problem\DeclaresProblemTypes;
use Ajajaj\Api\QueryParameter\DeclaresQueryParameters;
use Ajajaj\Catalogue\Code\DeclaresCodeSequences;

/**
 * The names this core publishes, from the same tagged declarations the container builds from,
 * minus what the test environment registers to stand in for a plugin.
 */
readonly class PublishedDeclarations
{
    private const string TEST_NAMESPACE = 'Ajajaj\\Tests\\';

    /**
     * @param iterable<DeclaresProblemTypes>    $problemTypes
     * @param iterable<DeclaresQueryParameters> $queryParameters
     * @param iterable<DeclaresCodeSequences>   $codeSequences
     */
    public function __construct(
        private iterable $problemTypes,
        private iterable $queryParameters,
        private iterable $codeSequences,
    ) {}

    /**
     * @return list<string>
     */
    public function problemTypeSlugs(): array
    {
        $slugs = [];

        foreach ($this->published($this->problemTypes) as $declaration) {
            foreach ($declaration->problemTypes() as $type) {
                $slugs[] = $type->slug;
            }
        }

        return $slugs;
    }

    /**
     * @return list<string> `<operation path> <wire name>`
     */
    public function queryParameters(): array
    {
        $parameters = [];

        foreach ($this->published($this->queryParameters) as $declaration) {
            foreach ($declaration->queryParameters() as $parameter) {
                $parameters[] = $parameter->operation->value . ' ' . $parameter->wireName();
            }
        }

        return $parameters;
    }

    /**
     * @return list<string>
     */
    public function codeSequencePrefixes(): array
    {
        $prefixes = [];

        foreach ($this->published($this->codeSequences) as $declaration) {
            \array_push($prefixes, ...$declaration->codeSequencePrefixes());
        }

        return $prefixes;
    }

    /**
     * @template Declaration of object
     *
     * @param iterable<Declaration> $declarations
     *
     * @return list<Declaration>
     */
    private function published(iterable $declarations): array
    {
        $published = [];

        foreach ($declarations as $declaration) {
            if (!\str_starts_with($declaration::class, self::TEST_NAMESPACE)) {
                $published[] = $declaration;
            }
        }

        return $published;
    }
}
