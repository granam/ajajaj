<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

readonly class DeclaredProblemTypeRegistry implements ProblemTypeRegistry
{
    /** @var array<class-string<ProvidesApiProblem>, ProblemType> */
    private array $types;

    /** @param iterable<DeclaresProblemTypes> $declarations */
    public function __construct(iterable $declarations)
    {
        $types = [];
        $declaredBy = [];
        $exceptionBySlug = [];

        foreach ($declarations as $declaration) {
            /** @var array<string, ProblemType> $declared an implementer's docblock proves nothing */
            $declared = $declaration->problemTypes();

            foreach ($declared as $exception => $type) {
                if (!\is_a($exception, ProvidesApiProblem::class, allow_string: true)) {
                    throw new Exceptions\DeclaredClassIsNotProblem($exception, $declaration::class);
                }

                if (isset($declaredBy[$exception])) {
                    throw new Exceptions\ProblemTypeDeclaredTwice(
                        $exception,
                        $declaration::class,
                        $declaredBy[$exception],
                    );
                }

                // Two kinds of error under one `type` could not be told apart by any client.
                if (isset($exceptionBySlug[$type->slug])) {
                    throw new Exceptions\ProblemSlugDeclaredTwice(
                        $type->slug,
                        $exception,
                        $exceptionBySlug[$type->slug],
                    );
                }

                $types[$exception] = $type;
                $declaredBy[$exception] = $declaration::class;
                $exceptionBySlug[$type->slug] = $exception;
            }
        }

        $this->types = $types;
    }

    public function typeOf(string $exception): ProblemType
    {
        for ($class = $exception; $class !== false; $class = \get_parent_class($class)) {
            if (isset($this->types[$class])) {
                return $this->types[$class];
            }
        }

        throw new Exceptions\ProblemTypeNotDeclared($exception);
    }

    public function all(): array
    {
        return $this->types;
    }
}
