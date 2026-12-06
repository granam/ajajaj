<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\QueryParameter;

use Ajajaj\Api\QueryParameter\DeclaresQueryParameters;
use Ajajaj\Api\QueryParameter\Exceptions\QueryParameterDeclaredTwice;
use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Api\QueryParameter\QueryParameter;
use Ajajaj\Api\QueryParameter\QueryParameterRegistry;
use Ajajaj\Api\QueryParameter\QueryParameterRegistryPass;
use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * A parameter declared outside the catalogue is accepted, documented and still exclusive.
 *
 * The three properties have to hold together, and each fails differently on its own: a name
 * accepted but undocumented is input the API cannot describe; documented but refused is a
 * contract it does not honour; and either without the collision check lets two modules mean
 * different things by one name, decided by service registration order.
 *
 * PluginQueryParameters stands outside `Ajajaj\Catalogue` deliberately — see its docblock.
 */
class DeclaredQueryParameterTest extends WorkerModeWebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Locale('cs', default: true));

        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Popis.');
        $entityManager->persist($product);
        $entityManager->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonFor(string $uri): array
    {
        $this->client->request('GET', $uri);

        return ResponseBody::json($this->client->getResponse());
    }

    /**
     * The whole point: a module that cannot edit ProductCollectionProvider adds a name it
     * accepts. Before declarations this was impossible without editing a core constant.
     */
    #[Test]
    public function a_parameter_declared_outside_the_catalogue_is_accepted(): void
    {
        $this->client->request('GET', '/products?customerGroup=wholesale');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /**
     * Accepting a name is not enough — an API that takes input it does not describe has
     * stopped being able to publish its own contract, which is why the wildcard prefix was
     * refused. The same declaration therefore has to reach `/openapi`.
     */
    #[Test]
    public function a_declared_parameter_is_published_in_the_documentation(): void
    {
        $documentation = $this->jsonFor('/openapi.json');

        $byName = \array_column(self::parametersOf($documentation, '/products'), 'in', 'name');

        self::assertSame('query', $byName['customerGroup'] ?? null);
        // The catalogue's own parameters travel the same path, so declaring did not cost
        // the endpoint the documentation it already published.
        self::assertSame('query', $byName['limit'] ?? null);
        self::assertSame('query', $byName['countMode'] ?? null);
        // A header is not a query parameter and stays where it was written by hand.
        self::assertSame('header', $byName['Accept-Language'] ?? null);
    }

    /**
     * Declaring one name does not open the endpoint. This is what separates a union of
     * declarations from the wildcard prefix CLAUDE.md refuses.
     */
    #[Test]
    public function an_undeclared_name_is_still_refused(): void
    {
        $problem = $this->jsonFor('/products?customerGrup=wholesale');

        self::assertSame('/errors/query-parameter-unknown', $problem['type']);
        self::assertSame('customerGrup', self::givenParameter($problem));
    }

    /**
     * A client correcting a typo is offered the union, so a plugin's parameter is
     * discoverable from the error rather than only from the documentation.
     */
    #[Test]
    public function the_published_accepted_set_is_the_union_of_declarations(): void
    {
        $allowed = self::allowedNames($this->jsonFor('/products?nonsense=1'));

        self::assertContains('customerGroup', $allowed);
        self::assertContains('limit', $allowed);
    }

    /**
     * A plugin's multi-value parameter gets the `[]` convention whole: the bracketed name is
     * what the endpoint accepts, what it publishes, and what it offers a client correcting a
     * typo.
     *
     * Declared by a module outside `Ajajaj\Catalogue`, because a convention core applies only
     * to its own parameters is one a plugin author discovers is missing. The mechanism lives
     * in `QueryParameter::wireName()`, so nothing about the bracket is the catalogue's to
     * implement — this proves that rather than assuming it.
     */
    #[Test]
    public function a_declared_multi_value_parameter_carries_its_brackets_everywhere(): void
    {
        $allowed = self::allowedNames($this->jsonFor('/products?nonsense=1'));

        self::assertContains('warehouse[]', $allowed);
        self::assertNotContains('warehouse', $allowed, 'One name, one shape.');

        // And the bare spelling is refused as a shape mistake rather than an unknown name,
        // with the bracketed one as the remedy.
        $problem = $this->jsonFor('/products?warehouse=brno');

        self::assertSame('/errors/query-parameter-has-wrong-shape', $problem['type']);
        self::assertSame('warehouse', self::givenParameter($problem));

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);

        $expected = $metadata['expected'];
        self::assertIsArray($expected);
        self::assertSame('warehouse[]', $expected['parameter']);
    }

    /**
     * And the accepted spelling is accepted — the half that would otherwise pass by refusing
     * everything.
     */
    #[Test]
    public function a_declared_multi_value_parameter_accepts_its_bracketed_form(): void
    {
        $this->client->request('GET', '/products?warehouse[]=brno&warehouse[]=praha');

        self::assertSame(
            200,
            $this->client->getResponse()->getStatusCode(),
            'A declared parameter in its accepted shape is not a client mistake.',
        );
    }

    /**
     * A parameter belongs to the operation it was declared for.
     *
     * `customerGroup` is declared on the collection alone, so offering it on the detail
     * endpoint would send a client correcting a typo towards a name that endpoint also
     * refuses — the failure the per-endpoint set exists to prevent.
     */
    #[Test]
    public function a_declaration_reaches_only_the_operation_it_names(): void
    {
        $problem = $this->jsonFor('/products/1560?customerGroup=wholesale');

        self::assertSame('/errors/query-parameter-unknown', $problem['type']);
        self::assertSame(['currency'], self::allowedNames($problem));
    }

    /**
     * Two modules cannot mean different things by one name.
     *
     * Asserted against the registry directly because the container is where it is enforced:
     * QueryParameterRegistryPass builds the declarations at compile time, so a real
     * collision stops the build rather than reaching a test. This pins the behaviour that
     * pass depends on — a duplicate throws rather than one silently winning.
     */
    #[Test]
    public function two_modules_declaring_one_name_on_one_operation_is_refused(): void
    {
        $this->expectException(QueryParameterDeclaredTwice::class);

        new QueryParameterRegistry([
            self::declaring(new QueryParameter(
                name: 'customerGroup',
                operation: OperationName::ProductCollection,
                description: 'One module.',
                schema: ['type' => 'string'],
            )),
            self::declaring(new QueryParameter(
                name: 'customerGroup',
                operation: OperationName::ProductCollection,
                description: 'Another module, same name.',
                schema: ['type' => 'integer'],
            )),
        ]);
    }

    /**
     * Two modules claiming one base name in *different shapes* collide too, and this is the
     * case that escaped: `warehouse` and `warehouse[]` are two distinct wire names, so keying
     * the collision check on the wire name found no duplicate at all.
     *
     * The damage was worse than a missed error. Both spellings became accepted, so the shape
     * check never fired for either — the endpoint took `warehouse` and `warehouse[]` alike,
     * silently switching off the "one name, one shape" discipline for that name, and neither
     * module was told another had claimed it.
     */
    #[Test]
    public function two_modules_declaring_one_name_in_different_shapes_is_refused(): void
    {
        $this->expectException(QueryParameterDeclaredTwice::class);

        new QueryParameterRegistry([
            self::declaring(new QueryParameter(
                name: 'warehouse',
                operation: OperationName::ProductCollection,
                description: 'One module, taking one value.',
                schema: ['type' => 'string'],
            )),
            self::declaring(new QueryParameter(
                name: 'warehouse',
                operation: OperationName::ProductCollection,
                description: 'Another module, taking several.',
                schema: ['type' => 'string'],
                multiValue: true,
            )),
        ]);
    }

    /**
     * The message names both declaring classes.
     *
     * A collision is resolved by editing one of two files, and naming only the loser pointed
     * at whichever the container reached first — routinely a core declaration the author
     * never touched. Being told to rename the file you must not rename is worse than being
     * told nothing.
     */
    #[Test]
    public function a_collision_names_both_declarations(): void
    {
        $first = self::declaring(new QueryParameter(
            name: 'customerGroup',
            operation: OperationName::ProductCollection,
            description: 'One module.',
            schema: ['type' => 'string'],
        ));
        $second = self::declaring(new QueryParameter(
            name: 'customerGroup',
            operation: OperationName::ProductCollection,
            description: 'Another module, same name.',
            schema: ['type' => 'integer'],
        ));

        try {
            new QueryParameterRegistry([$first, $second]);
            self::fail('A duplicate declaration must be refused.');
        } catch (QueryParameterDeclaredTwice $collision) {
            self::assertStringContainsString($first::class, $collision->getMessage());
            self::assertStringContainsString($second::class, $collision->getMessage());
        }
    }

    /**
     * A declaration that cannot be constructed at compile time is refused by name.
     *
     * The pass builds each tagged declaration while the container compiles, so one taking
     * constructor arguments cannot be built at all. Left to `new`, that surfaced as a raw
     * `ArgumentCountError` naming neither the tag nor the rule — the only branch of this pass
     * whose diagnosis was worse than its neighbours', and for no better reason than that PHP
     * raised it first. The three sibling guards each name the service and say what to do.
     */
    #[Test]
    public function a_declaration_needing_constructor_arguments_is_refused_by_name(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('plugin.needs_arguments', new Definition(NeedsArguments::class)
            ->addTag(QueryParameterRegistryPass::TAG));

        $refusal = self::refusalOf($container);

        self::assertStringContainsString('plugin.needs_arguments', $refusal->getMessage());
        self::assertStringContainsString(NeedsArguments::class, $refusal->getMessage());
        self::assertStringContainsString(
            'constructed while the container compiles',
            $refusal->getMessage(),
            'The message must say why a declaration can take no arguments.',
        );
    }

    /**
     * An abstract declaration, or one hiding its constructor, is refused by name too.
     *
     * Both report zero *required* constructor parameters, so a check on arity alone waved
     * them through to `new` and the raw `Error` this guard exists to replace. The singleton
     * is the realistic one: `private __construct` plus a static factory is an ordinary thing
     * to do to a class nobody should instantiate twice.
     */
    #[Test]
    public function a_declaration_that_cannot_be_instantiated_is_refused_by_name(): void
    {
        foreach ([AbstractDeclaration::class, PrivatelyConstructed::class] as $class) {
            $container = new ContainerBuilder();
            $container->setDefinition('plugin.not_instantiable', new Definition($class)
                ->addTag(QueryParameterRegistryPass::TAG));

            $refusal = self::refusalOf($container);

            self::assertStringContainsString('plugin.not_instantiable', $refusal->getMessage(), $class);
            self::assertStringContainsString($class, $refusal->getMessage(), $class);
            self::assertStringContainsString('cannot be constructed', $refusal->getMessage(), $class);
        }
    }

    /**
     * A declaration whose definition carries arguments is refused rather than built without
     * them — the silent one of the three.
     *
     * The pass builds the declaration itself, so a configured argument is simply not applied.
     * With an *optional* constructor parameter nothing errors: the pass checks the names the
     * default produces while the container later builds the service with the real argument,
     * so a duplicate the argument introduces walks past the very check this pass is.
     */
    #[Test]
    public function a_declaration_configured_with_arguments_is_refused(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('plugin.configured', new Definition(OptionallyConfigured::class)
            ->addTag(QueryParameterRegistryPass::TAG)
            ->setArguments(['wholesale']));

        $refusal = self::refusalOf($container);

        self::assertStringContainsString('plugin.configured', $refusal->getMessage());
        self::assertStringContainsString('argument', $refusal->getMessage());
    }

    /**
     * The refusal the pass raises for a container it cannot resolve.
     *
     * Named rather than caught inline, so each test says which branch it means through the
     * message it asserts — a bare `catch (LogicException)` would also swallow the alias,
     * missing-class and wrong-interface guards and pass on the wrong one.
     */
    private static function refusalOf(ContainerBuilder $container): \LogicException
    {
        try {
            new QueryParameterRegistryPass()->process($container);
        } catch (\LogicException $refusal) {
            return $refusal;
        }

        self::fail('A declaration the pass cannot construct must fail the build.');
    }

    /**
     * The same name on two operations is not a collision — `currency` is genuinely both
     * endpoints' parameter, and the catalogue declares it twice today.
     */
    #[Test]
    public function one_name_on_two_operations_is_not_a_collision(): void
    {
        $registry = new QueryParameterRegistry([
            self::declaring(
                new QueryParameter(
                    name: 'currency',
                    operation: OperationName::ProductCollection,
                    description: 'On the collection.',
                    schema: ['type' => 'string'],
                ),
                new QueryParameter(
                    name: 'currency',
                    operation: OperationName::Product,
                    description: 'And on one product.',
                    schema: ['type' => 'string'],
                ),
            ),
        ]);

        self::assertSame(['currency'], $registry->acceptedNames(OperationName::ProductCollection));
        self::assertSame(['currency'], $registry->acceptedNames(OperationName::Product));
    }

    /**
     * Names are case-sensitive per RFC 3986, so a casing slip is a different parameter
     * rather than a near-miss — the reason `countmode` is refused rather than helpfully
     * accepted.
     */
    #[Test]
    public function a_declared_name_is_matched_case_sensitively(): void
    {
        $registry = self::getContainer()->get('test.ajajaj.api.query_parameter_registry');

        self::assertTrue($registry->accepts(OperationName::ProductCollection, 'customerGroup'));
        self::assertFalse($registry->accepts(OperationName::ProductCollection, 'customergroup'));
    }

    /**
     * The parameters one path publishes, narrowed where the decoded body enters typed code.
     *
     * A decoded JSON body is `array<string, mixed>` by construction, so every step down into
     * it has to be narrowed rather than indexed through. Done once here instead of at each
     * assertion, which is what keeps the tests readable and the analysis honest.
     *
     * @param array<string, mixed> $documentation
     *
     * @return list<array<mixed, mixed>>
     */
    private static function parametersOf(array $documentation, string $path): array
    {
        $paths = $documentation['paths'];
        self::assertIsArray($paths);
        $operation = $paths[$path];
        self::assertIsArray($operation);
        $get = $operation['get'];
        self::assertIsArray($get);
        $parameters = $get['parameters'];
        self::assertIsArray($parameters);

        $narrowed = [];

        foreach ($parameters as $parameter) {
            self::assertIsArray($parameter);
            $narrowed[] = $parameter;
        }

        return $narrowed;
    }

    /**
     * @param array<string, mixed> $problem
     *
     * @return list<mixed>
     */
    private static function allowedNames(array $problem): array
    {
        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);
        $expected = $metadata['expected'];
        self::assertIsArray($expected);
        $allowed = $expected['allowed'];
        self::assertIsList($allowed);

        return $allowed;
    }

    /**
     * @param array<string, mixed> $problem
     */
    private static function givenParameter(array $problem): mixed
    {
        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);
        $given = $metadata['given'];
        self::assertIsArray($given);

        return $given['parameter'];
    }

    private static function declaring(QueryParameter ...$parameters): DeclaresQueryParameters
    {
        return new readonly class (\array_values($parameters)) implements DeclaresQueryParameters {
            /**
             * @param list<QueryParameter> $parameters
             */
            public function __construct(private array $parameters) {}

            public function queryParameters(): array
            {
                return $this->parameters;
            }
        };
    }
}

/**
 * A declaration the pass cannot construct, for the guard above. Deliberately not tagged in
 * any configuration — it is handed to a ContainerBuilder the test owns.
 */
readonly class NeedsArguments implements DeclaresQueryParameters
{
    /**
     * @param non-empty-string $whatever
     */
    public function __construct(private string $whatever) {}

    public function queryParameters(): array
    {
        return [new QueryParameter(
            name: $this->whatever,
            operation: OperationName::ProductCollection,
            description: 'Never reached.',
            schema: ['type' => 'string'],
        )];
    }
}

/**
 * Abstract, so `new` cannot reach it however few arguments it declares.
 */
abstract class AbstractDeclaration implements DeclaresQueryParameters
{
    public function queryParameters(): array
    {
        return [];
    }
}

/**
 * The singleton shape: constructible only through a static factory.
 */
class PrivatelyConstructed implements DeclaresQueryParameters
{
    private function __construct() {}

    public static function create(): self
    {
        return new self();
    }

    public function queryParameters(): array
    {
        return [];
    }
}

/**
 * Constructible with no arguments, and configured with one anyway — the shape whose
 * declarations would silently differ between compile time and runtime.
 */
readonly class OptionallyConfigured implements DeclaresQueryParameters
{
    /**
     * @param non-empty-string $group
     */
    public function __construct(private string $group = 'retail') {}

    public function queryParameters(): array
    {
        return [new QueryParameter(
            name: $this->group,
            operation: OperationName::ProductCollection,
            description: 'Whichever group the container happened to pass.',
            schema: ['type' => 'string'],
        )];
    }
}
