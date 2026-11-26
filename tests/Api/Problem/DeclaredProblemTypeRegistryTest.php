<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\Problem;

use Ajajaj\Api\Problem\DeclaredProblemTypeRegistry;
use Ajajaj\Api\Problem\DeclaresProblemTypes;
use Ajajaj\Api\Problem\Exceptions\DeclaredClassIsNotProblem;
use Ajajaj\Api\Problem\Exceptions\ProblemSlugDeclaredTwice;
use Ajajaj\Api\Problem\Exceptions\ProblemTypeDeclaredTwice;
use Ajajaj\Api\Problem\Exceptions\ProblemTypeNotDeclared;
use Ajajaj\Api\Problem\ProblemType;
use Ajajaj\Api\Problem\ProblemTypeRegistryPass;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Ajajaj\Tests\Api\Problem\Fixture\ExampleProblem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

class DeclaredProblemTypeRegistryTest extends TestCase
{
    #[Test]
    public function a_declared_exception_is_published_with_its_type(): void
    {
        $type = new ProblemType('example-problem', 'Example problem');

        self::assertSame($type, self::registry([ExampleProblem::class => $type])->typeOf(ExampleProblem::class));
    }

    /** What a shop gets for subclassing one of ours, as when the type was inherited with the method. */
    #[Test]
    public function a_subclass_without_an_entry_takes_its_parents_type(): void
    {
        $type = new ProblemType('example-problem', 'Example problem');

        self::assertSame($type, self::registry([ExampleProblem::class => $type])->typeOf(DerivedExampleProblem::class));
    }

    #[Test]
    public function a_subclass_with_an_entry_keeps_its_own(): void
    {
        $own = new ProblemType('derived-example-problem', 'Derived example problem');
        $registry = self::registry([
            ExampleProblem::class => new ProblemType('example-problem', 'Example problem'),
            DerivedExampleProblem::class => $own,
        ]);

        self::assertSame($own, $registry->typeOf(DerivedExampleProblem::class));
    }

    #[Test]
    public function an_exception_without_any_entry_is_refused_by_name(): void
    {
        $this->expectException(ProblemTypeNotDeclared::class);
        $this->expectExceptionMessage(ExampleProblem::class);

        self::registry([])->typeOf(ExampleProblem::class);
    }

    #[Test]
    public function one_exception_declared_by_two_modules_is_refused(): void
    {
        $this->expectException(ProblemTypeDeclaredTwice::class);

        new DeclaredProblemTypeRegistry([new FirstProblemTypes(), new FirstProblemTypes()]);
    }

    #[Test]
    public function one_type_for_two_exceptions_stops_the_container_from_compiling(): void
    {
        $container = new ContainerBuilder();

        foreach ([FirstProblemTypes::class, SecondProblemTypes::class] as $class) {
            $container->setDefinition($class, new Definition($class)->addTag(ProblemTypeRegistryPass::TAG));
        }

        $this->expectException(ProblemSlugDeclaredTwice::class);
        $this->expectExceptionMessage('example-problem');

        new ProblemTypeRegistryPass()->process($container);
    }

    #[Test]
    #[DataProvider('classesThatAreNoProblem')]
    public function an_entry_for_what_is_no_problem_is_refused(string $class): void
    {
        $this->expectException(DeclaredClassIsNotProblem::class);

        /** @var class-string<ProvidesApiProblem> $class */
        self::registry([$class => new ProblemType('example-problem', 'Example problem')]);
    }

    /** @return iterable<string, array{string}> */
    public static function classesThatAreNoProblem(): iterable
    {
        yield 'a class that cannot be published' => [\RuntimeException::class];
        yield 'a class that no longer exists' => ['Ajajaj\\Tests\\Api\\Problem\\RemovedProblem'];
    }

    /** @param array<class-string<ProvidesApiProblem>, ProblemType> $types */
    private static function registry(array $types): DeclaredProblemTypeRegistry
    {
        return new DeclaredProblemTypeRegistry([
            new class ($types) implements DeclaresProblemTypes {
                /** @param array<class-string<ProvidesApiProblem>, ProblemType> $types */
                public function __construct(private readonly array $types) {}

                public function problemTypes(): array
                {
                    return $this->types;
                }
            },
        ]);
    }
}

class DerivedExampleProblem extends ExampleProblem {}

class OtherExampleProblem extends ExampleProblem {}

readonly class FirstProblemTypes implements DeclaresProblemTypes
{
    public function problemTypes(): array
    {
        return [ExampleProblem::class => new ProblemType('example-problem', 'Example problem')];
    }
}

readonly class SecondProblemTypes implements DeclaresProblemTypes
{
    public function problemTypes(): array
    {
        return [OtherExampleProblem::class => new ProblemType('example-problem', 'Another title')];
    }
}
