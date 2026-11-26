<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\Problem;

use Ajajaj\Api\Problem\DeclaredProblemTypeRegistry;
use Ajajaj\Api\Problem\DeclaresProblemTypes;
use Ajajaj\Api\Problem\DocumentsProblemType;
use Ajajaj\Api\Problem\Exceptions\ProblemTypeNotDeclared;
use Ajajaj\Api\Problem\ProblemSchemaOpenApiFactory;
use Ajajaj\Api\Problem\ProblemType;
use Ajajaj\Tests\Api\Problem\Fixture\ExampleProblem;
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

        $factory = new ProblemSchemaOpenApiFactory(
            new class implements OpenApiFactoryInterface {
                public function __invoke(array $context = []): OpenApi
                {
                    return new OpenApi(new InfoModel('Example', '1'), [], new PathsModel());
                }
            },
            new DeclaredProblemTypeRegistry([
                new class implements DeclaresProblemTypes {
                    public function problemTypes(): array
                    {
                        return [ExampleProblem::class => new ProblemType('example-problem', 'Example problem')];
                    }
                },
            ]),
            [
                new class ($subclass::class) implements DocumentsProblemType {
                    /** @param class-string<ExampleProblem> $documented */
                    public function __construct(private readonly string $documented) {}

                    public function documentedException(): string
                    {
                        return $this->documented;
                    }

                    public function metadataProperties(): array
                    {
                        return [];
                    }

                    public function description(): string
                    {
                        return 'The example, narrowed.';
                    }
                },
            ],
        );

        $this->expectException(ProblemTypeNotDeclared::class);

        $factory();
    }
}
