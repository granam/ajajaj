<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\Problem;

use Ajajaj\Api\Problem\DeclaredProblemTypeRegistry;
use Ajajaj\Api\Problem\DocumentsProblemType;
use Ajajaj\Api\Problem\Exceptions\ProblemSchemaPublishedTwice;
use Ajajaj\Api\Problem\Exceptions\ProblemTypeNotDeclared;
use Ajajaj\Api\Problem\ProblemSchemaOpenApiFactory;
use Ajajaj\Api\Problem\ProblemType;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Ajajaj\Tests\Api\Problem\Fixture\ExampleProblem;
use Ajajaj\Tests\Api\Problem\Fixture\ExampleProblemDocumentation;
use Ajajaj\Tests\Api\Problem\Fixture\ExampleProblemTypes;
use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Info as InfoModel;
use ApiPlatform\OpenApi\Model\Paths as PathsModel;
use ApiPlatform\OpenApi\OpenApi;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ProblemSchemaOpenApiFactoryTest extends TestCase
{
    /**
     * A subclass is published as its parent. Documented under that type, its schema would take the
     * parent's component name, and if the parent is documented too, one would replace the other.
     */
    #[Test]
    public function documenting_an_exception_that_has_no_type_of_its_own_is_refused(): void
    {
        $subclass = new class extends ExampleProblem {};

        $factory = self::factory(
            [ExampleProblem::class => new ProblemType('example-problem', 'Example problem')],
            new ExampleProblemDocumentation($subclass::class),
        );

        $this->expectException(ProblemTypeNotDeclared::class);

        $factory();
    }

    #[Test]
    public function two_documentations_of_one_problem_type_are_refused(): void
    {
        $second = new class extends ExampleProblemDocumentation {};

        $factory = self::factory(
            [ExampleProblem::class => new ProblemType('example-problem', 'Example problem')],
            new ExampleProblemDocumentation(),
            $second,
        );

        $this->expectException(ProblemSchemaPublishedTwice::class);
        $this->expectExceptionMessage(\sprintf(
            '%s and %s both publish the "ProblemExampleProblem" schema',
            ExampleProblemDocumentation::class,
            $second::class,
        ));

        $factory();
    }

    /** The registry lets both slugs through, and the schema name is what one would overwrite. */
    #[Test]
    public function two_problem_types_sharing_a_schema_name_are_refused(): void
    {
        $other = new class extends ExampleProblem {};

        $factory = self::factory(
            [
                ExampleProblem::class => new ProblemType('example-problem', 'Example problem'),
                $other::class => new ProblemType('example--problem', 'Another example problem'),
            ],
            new ExampleProblemDocumentation(),
            new ExampleProblemDocumentation($other::class),
        );

        $this->expectException(ProblemSchemaPublishedTwice::class);

        $factory();
    }

    /** @param array<class-string<ProvidesApiProblem>, ProblemType> $types */
    private static function factory(
        array $types,
        DocumentsProblemType ...$documentation,
    ): ProblemSchemaOpenApiFactory {
        return new ProblemSchemaOpenApiFactory(
            new class implements OpenApiFactoryInterface {
                public function __invoke(array $context = []): OpenApi
                {
                    return new OpenApi(new InfoModel('Example', '1'), [], new PathsModel());
                }
            },
            new DeclaredProblemTypeRegistry([new ExampleProblemTypes($types)]),
            $documentation,
        );
    }
}
