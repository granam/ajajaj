<?php

declare(strict_types=1);

namespace Ajajaj\Tests\CodingRules;

use Ajajaj\Api\Problem\DocumentsProblemType;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Types\BooleanType;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

/**
 * The rules marked with a tick in docs/implementation/naming.md.
 */
class NamingConventionsTest extends KernelTestCase
{
    private const string ROOT = __DIR__ . '/../..';

    /** Such an interface says what its implementer does, so it lends it no suffix. */
    private const string CAPABILITY_PATTERN = '/^(Declares|Documents|Provides|Resolves|Relatively)/';

    private const string SERVICE_ID_PATTERN = '/^ajajaj\.(?<module>[a-z_]+)\.(?<thing>[a-z0-9_]+)$/';

    private const string TAG_PATTERN = '/^ajajaj\.[a-z_]+\.[a-z0-9_]+(?<!s)$/';

    /** How exception names read when they sound like a thing rather than like what happened. */
    private const string THING_LIKE_NAME_PATTERN = '/^(Duplicate|Invalid|Malformed|Misshapen|Multiple|No(?=[A-Z])|Undeclared|Unflagged|Unknown|Unreadable|Unsupported|Unusable)|HasNo|Without/';

    #[Test]
    public function no_type_is_suffixed_with_its_kind(): void
    {
        self::assertSame([], \array_values(\array_filter(
            \array_keys(self::types('src', 'tests')),
            static fn(string $type): bool => \preg_match('/(Exception|Interface|Trait)$/', $type) === 1,
        )));
    }

    #[Test]
    public function a_short_class_name_is_used_once(): void
    {
        $byShortName = [];

        foreach (\array_keys(self::types('src', 'tests')) as $type) {
            $byShortName[self::shortName($type)][] = $type;
        }

        self::assertSame([], \array_filter($byShortName, static fn(array $types): bool => \count($types) > 1));
    }

    #[Test]
    public function every_exception_is_in_an_exceptions_folder(): void
    {
        $exceptions = self::exceptions();
        self::assertNotSame([], $exceptions);

        self::assertSame([], \array_values(\array_filter(
            \array_map(static fn(\ReflectionClass $class): string => $class->getName(), $exceptions),
            static fn(string $name): bool => \preg_match('/\\\\Exceptions\\\\[^\\\\]+$/', $name) !== 1,
        )));
    }

    #[Test]
    public function an_exception_name_reads_as_what_happened(): void
    {
        $thingLike = [];

        foreach (self::exceptions() as $class) {
            if (\preg_match(self::THING_LIKE_NAME_PATTERN, $class->getShortName()) === 1) {
                $thingLike[] = $class->getName();
            }
        }

        self::assertSame([], $thingLike);
    }

    #[Test]
    public function an_exception_is_beside_what_throws_it(): void
    {
        $thrownFrom = [];

        foreach (self::exceptions() as $class) {
            $thrownFrom[$class->getName()] = [];
        }

        foreach (self::phpFiles('src') as $file) {
            [$namespace, $created] = self::namespaceAndCreatedClasses($file);

            foreach ($created as $class) {
                if (isset($thrownFrom[$class]) && self::reflect($class)->getFileName() !== \realpath($file)) {
                    $thrownFrom[$class][$namespace] = true;
                }
            }
        }

        self::assertNotSame([], \array_filter($thrownFrom));
        $misplaced = [];

        foreach (\array_filter($thrownFrom) as $class => $namespaces) {
            $expected = self::exceptionsNamespaceFor(\array_keys($namespaces));

            if (self::reflect($class)->getNamespaceName() !== $expected) {
                $misplaced[] = $class . ' belongs in ' . $expected;
            }
        }

        self::assertSame([], $misplaced);
    }

    #[Test]
    public function an_implementation_ends_in_its_interfaces_name(): void
    {
        $misnamed = [];

        foreach (self::classes('src', 'tests') as $class) {
            if ($class->isInterface()) {
                continue;
            }

            $parent = $class->getParentClass();

            foreach ($class->getInterfaces() as $interface) {
                if (
                    !\str_starts_with($interface->getName(), 'Ajajaj\\')
                    || \preg_match(self::CAPABILITY_PATTERN, $interface->getShortName()) === 1
                    || ($parent !== false && $parent->implementsInterface($interface->getName()))
                    || \str_ends_with($class->getShortName(), $interface->getShortName())
                ) {
                    continue;
                }

                $misnamed[] = $class->getName() . ' implements ' . $interface->getShortName();
            }
        }

        self::assertSame([], $misnamed);
    }

    #[Test]
    public function a_problem_type_is_named_after_its_exception(): void
    {
        $published = [];
        $documentations = [];
        $wrong = [];

        foreach (self::classes('src') as $class) {
            if ($class->isInterface()) {
                continue;
            }

            if ($class->implementsInterface(ProvidesApiProblem::class)) {
                $words = \str_replace('_', ' ', self::snakeCase($class->getShortName()));
                $slug = \str_replace(' ', '-', $words);
                $code = self::codeWithoutComments((string) $class->getFileName());

                if (self::literalsGivenTo('type', $code) !== [$slug]) {
                    $wrong[] = $class->getName() . ' should publish the one literal slug ' . $slug;
                }

                $title = \str_starts_with($words, 'api ') ? 'API' . \substr($words, 3) : \ucfirst($words);

                if (self::literalsGivenTo('title', $code) !== [$title]) {
                    $wrong[] = $class->getName() . ' should have the one literal title "' . $title . '"';
                }

                if (\in_array($slug, $published, true)) {
                    $wrong[] = $class->getName() . ' publishes a slug another exception has: ' . $slug;
                }

                $published[$class->getShortName()] = $slug;
            }

            if ($class->implementsInterface(DocumentsProblemType::class)) {
                $documentations[] = $class;
            }
        }

        self::assertNotSame([], $published);
        self::assertNotSame([], $documentations);

        foreach ($documentations as $class) {
            $documentation = $class->newInstance();
            self::assertInstanceOf(DocumentsProblemType::class, $documentation);
            $documented = \preg_replace('/Documentation$/', '', $class->getShortName(), count: $suffixes);

            if ($suffixes !== 1 || ($published[$documented] ?? null) !== $documentation->typeSlug()) {
                $wrong[] = $class->getName() . ' documents ' . $documentation->typeSlug();
            }
        }

        self::assertSame([], $wrong);
    }

    #[Test]
    public function constants_follow_the_rules(): void
    {
        $wrong = [];

        foreach (self::classes('src', 'tests') as $class) {
            foreach ($class->getReflectionConstants() as $constant) {
                if ($constant->getDeclaringClass()->getName() !== $class->getName() || $constant->isEnumCase()) {
                    continue;
                }

                $name = $class->getShortName() . '::' . $constant->getName();
                $value = $constant->getValue();

                if (\preg_match('/(^|_)(MAX|MIN)(_|$)/', $constant->getName()) === 1) {
                    $wrong[] = $name . ' abbreviates a limit';
                }

                if (!\is_string($value)) {
                    continue;
                }

                if (
                    \preg_match('/^([#\/~]).+\1[imsxuADSUXJ]*$/s', $value) === 1
                    && !\str_ends_with($constant->getName(), '_PATTERN')
                ) {
                    $wrong[] = $name . ' holds a regular expression';
                }

                if (\preg_match('/^ajajaj_[a-z_]+$/', $value) === 1) {
                    $wrong[] = $name . ' is a key without the leading underscore';
                }
            }
        }

        self::assertSame([], $wrong);
    }

    #[Test]
    public function a_service_id_follows_from_its_class(): void
    {
        $services = self::services('services.yaml');
        $seams = [];

        foreach ($services as $name => $definition) {
            $target = \is_array($definition) ? ($definition['alias'] ?? null) : null;

            if (\is_string($target) && \str_starts_with($name, 'Ajajaj\\') && \interface_exists($name)) {
                $seams[$target] = self::reflect($name)->getShortName();
            }
        }

        $checked = 0;
        $wrong = [];

        foreach ($services as $id => $definition) {
            if (!\str_starts_with($id, 'ajajaj.')) {
                continue;
            }

            if (\preg_match(self::SERVICE_ID_PATTERN, $id, $parts) !== 1) {
                $wrong[] = $id . ' is not ajajaj.<module>.<thing>';

                continue;
            }

            $className = \is_array($definition) ? ($definition['class'] ?? null) : null;

            if (!\is_string($className) || !\str_starts_with($className, 'Ajajaj\\')) {
                continue;
            }

            ++$checked;
            $segment = \explode('\\', $className)[1];
            $module = $segment === 'Controller' ? 'api' : self::snakeCase($segment);
            $names = isset($seams[$id]) ? [$seams[$id]] : self::namesOfNonSeam(self::reflect($className));

            if ($parts['module'] !== $module || !\in_array($parts['thing'], self::thingsFor($names, $module), true)) {
                $wrong[] = $id . ' for ' . $className;
            }
        }

        self::assertNotSame(0, $checked);
        self::assertSame([], $wrong);
    }

    #[Test]
    public function test_services_and_aliases_follow_the_rules(): void
    {
        $wrong = [];
        $testOnly = 0;

        foreach (self::services('services_test.yaml') as $id => $definition) {
            $target = \is_string($definition) ? \ltrim($definition, '@') : null;
            $target ??= \is_array($definition) ? ($definition['alias'] ?? null) : null;

            $isPublicAlias = $target !== null && \is_array($definition) && ($definition['public'] ?? false) === true;

            if ($isPublicAlias || \str_starts_with($id, 'test.')) {
                if ($id !== 'test.' . (\is_string($target) ? $target : '')) {
                    $wrong[] = $id . ' is not test.<the id it aliases>';
                }

                continue;
            }

            // An abstract definition under its class name is a template, never a service.
            $isTemplate = \is_array($definition)
                && ($definition['abstract'] ?? false) === true
                && ($definition['class'] ?? $id) === $id
                && \class_exists($id);

            if ($target !== null || $isTemplate) {
                continue;
            }

            ++$testOnly;

            if (\preg_match('/^ajajaj\.test\.[a-z0-9_]+$/', $id) !== 1) {
                $wrong[] = $id . ' is not ajajaj.test.<thing>';
            }
        }

        self::assertNotSame(0, $testOnly);
        self::assertSame([], $wrong);
    }

    #[Test]
    public function every_service_has_a_dotted_id(): void
    {
        $document = new \DOMDocument();
        self::assertTrue($document->load(self::getContainer()->getParameter('debug.container.dump')));

        $definitions = [];
        $usedByOurs = [];

        foreach ($document->getElementsByTagName('service') as $service) {
            if ($service->parentNode?->nodeName !== 'services') {
                continue;
            }

            $id = $service->getAttribute('id');
            $tags = [];

            foreach ($service->getElementsByTagName('tag') as $tag) {
                $tags[] = $tag->getAttribute('name');
            }

            if (\str_starts_with($id, 'ajajaj.')) {
                foreach ($service->getElementsByTagName('argument') as $argument) {
                    if ($argument->getAttribute('type') === 'service') {
                        $usedByOurs[$argument->getAttribute('id')] = true;
                    }
                }
            }

            if (\str_starts_with($id, 'Ajajaj\\') && $service->getAttribute('alias') === '') {
                $definitions[$id] = $tags;
            }
        }

        self::assertNotSame([], $definitions);
        self::assertNotSame([], $usedByOurs);
        $undotted = [];

        foreach ($definitions as $id => $tags) {
            // A fixture's base class is a dev dependency, so services.yaml must not name one.
            if (\array_intersect($tags, ['container.error', 'container.excluded', 'doctrine.fixture.orm']) !== []) {
                continue;
            }

            // Symfony tags every discovered class that can be reset, used or not.
            if (isset($usedByOurs[$id]) || \array_diff($tags, ['container.no_preload', 'kernel.reset']) !== []) {
                $undotted[] = $id;
            }
        }

        self::assertSame([], $undotted);
    }

    #[Test]
    public function a_tag_names_one_tagged_service(): void
    {
        $tags = [];

        foreach (['services.yaml', 'services_test.yaml'] as $file) {
            \array_push($tags, ...self::tagsIn(self::yaml($file)));
        }

        foreach (self::classes('src') as $class) {
            $constant = $class->getReflectionConstant('TAG');

            if ($constant !== false && \is_string($constant->getValue())) {
                $tags[] = $constant->getValue();
            }
        }

        self::assertNotSame([], $tags);
        self::assertSame([], \array_values(\array_unique(\array_filter(
            $tags,
            static fn(string $tag): bool => \str_starts_with($tag, 'ajajaj')
                && \preg_match(self::TAG_PATTERN, $tag) !== 1,
        ))));
    }

    #[Test]
    public function a_test_named_after_a_class_mirrors_its_folder(): void
    {
        $sources = [];

        foreach (self::phpFiles('src') as $file) {
            $sources[\basename($file, '.php')][] = \substr($file, \strlen(self::ROOT . '/src/'), -4);
        }

        $misplaced = [];

        foreach (self::phpFiles('tests') as $file) {
            $name = \basename($file, '.php');
            $subjects = $sources[\substr($name, 0, -4)] ?? [];

            if (!\str_ends_with($name, 'Test') || \count($subjects) !== 1) {
                continue;
            }

            if ($file !== self::ROOT . '/tests/' . $subjects[0] . 'Test.php') {
                $misplaced[] = \substr($file, \strlen(self::ROOT) + 1) . ' tests src/' . $subjects[0] . '.php';
            }
        }

        self::assertSame([], $misplaced);
    }

    #[Test]
    public function a_data_provider_is_named_for_its_cases(): void
    {
        $wrong = [];

        foreach (self::phpFiles('tests') as $file) {
            \preg_match_all('/DataProvider\(\'(provide\w*)\'\)/', (string) \file_get_contents($file), $matches);
            \array_push($wrong, ...$matches[1]);
        }

        self::assertSame([], $wrong);
    }

    #[Test]
    public function boolean_columns_and_indexes_follow_the_rules(): void
    {
        $tables = self::getContainer()->get(Connection::class)->createSchemaManager()->introspectTables();
        self::assertNotSame([], $tables);
        $wrong = [];

        foreach ($tables as $table) {
            $tableName = $table->getObjectName()->toString();

            foreach ($table->getColumns() as $column) {
                $columnName = $column->getObjectName()->toString();

                if ($column->getType() instanceof BooleanType && !\str_starts_with(\trim($columnName, '"'), 'is_')) {
                    $wrong[] = $tableName . '.' . $columnName . ' is a boolean';
                }
            }

            foreach ($table->getIndexes() as $index) {
                $indexName = \trim($index->getObjectName()->toString(), '"');

                if (\preg_match('/(_pkey|^primary|^(idx|uniq)_[0-9a-f]{8,})$/i', $indexName) === 1) {
                    continue;
                }

                $prefix = ($index->getType() === IndexType::UNIQUE ? 'uniq_' : 'idx_') . \trim($tableName, '"') . '_';

                if (!\str_starts_with($indexName, $prefix)) {
                    $wrong[] = $indexName . ' should start with ' . $prefix;
                }
            }
        }

        self::assertSame([], $wrong);
    }

    /** @return list<string> */
    private static function phpFiles(string ...$directories): array
    {
        $paths = \array_map(static fn(string $directory): string => self::ROOT . '/' . $directory, $directories);
        $files = [];

        foreach (Finder::create()->files()->name('*.php')->in($paths)->sortByName() as $file) {
            $files[] = $file->getPathname();
        }

        return $files;
    }

    /** @return array<string, string> every named type, mapped to the file declaring it */
    private static function types(string ...$directories): array
    {
        $types = [];

        foreach (self::phpFiles(...$directories) as $file) {
            $namespace = '';
            $tokens = \array_values(\array_filter(
                \PhpToken::tokenize((string) \file_get_contents($file)),
                static fn(\PhpToken $token): bool => !$token->isIgnorable(),
            ));

            foreach ($tokens as $position => $token) {
                $next = $tokens[$position + 1] ?? null;

                if ($next === null) {
                    continue;
                }

                if ($token->is(\T_NAMESPACE)) {
                    $namespace = $next->text;
                } elseif ($token->is([\T_CLASS, \T_INTERFACE, \T_TRAIT, \T_ENUM]) && $next->is(\T_STRING)) {
                    $types[$namespace . '\\' . $next->text] = $file;
                }
            }
        }

        return $types;
    }

    /**
     * A class is created by `new Name` or by a call to one of its named constructors.
     *
     * @return array{string, list<string>} the file's namespace, and each class it creates
     */
    private static function namespaceAndCreatedClasses(string $file): array
    {
        $tokens = \array_values(\array_filter(
            \PhpToken::tokenize((string) \file_get_contents($file)),
            static fn(\PhpToken $token): bool => !$token->isIgnorable(),
        ));
        $names = [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED];
        $namespace = '';
        $imports = [];
        $created = [];

        foreach ($tokens as $position => $token) {
            [$next, $second, $third] = [
                $tokens[$position + 1] ?? null,
                $tokens[$position + 2] ?? null,
                $tokens[$position + 3] ?? null,
            ];

            if ($next === null) {
                continue;
            }

            if ($token->is(\T_NAMESPACE)) {
                $namespace = $next->text;
            } elseif ($token->is(\T_USE) && $next->is($names)) {
                $alias = $second?->is(\T_AS) ? $third?->text : self::shortName($next->text);
                $imports[(string) $alias] = \ltrim($next->text, '\\');
            } elseif ($token->is(\T_NEW) && $next->is($names)) {
                $created[] = self::resolvedName($next, $namespace, $imports);
            } elseif (
                $token->is($names)
                && $next->is(\T_DOUBLE_COLON)
                && $second?->is(\T_STRING)
                && $third?->text === '('
            ) {
                $created[] = self::resolvedName($token, $namespace, $imports);
            }
        }

        return [$namespace, $created];
    }

    /** @param array<string, string> $imports */
    private static function resolvedName(\PhpToken $name, string $namespace, array $imports): string
    {
        if ($name->is(\T_NAME_FULLY_QUALIFIED)) {
            return \substr($name->text, 1);
        }

        $segments = \explode('\\', $name->text);
        $segments[0] = $imports[$segments[0]] ?? $namespace . '\\' . $segments[0];

        return \implode('\\', $segments);
    }

    /** @param non-empty-list<string> $throwingNamespaces */
    private static function exceptionsNamespaceFor(array $throwingNamespaces): string
    {
        $shared = \explode('\\', $throwingNamespaces[0]);

        foreach ($throwingNamespaces as $namespace) {
            $segments = \explode('\\', $namespace);
            $length = 0;

            while (isset($shared[$length], $segments[$length]) && $shared[$length] === $segments[$length]) {
                ++$length;
            }

            $shared = \array_slice($shared, 0, $length);
        }

        if (\end($shared) === 'Exceptions') {
            \array_pop($shared);
        }

        return \implode('\\', [...$shared, 'Exceptions']);
    }

    /** @return list<\ReflectionClass<object>> */
    private static function classes(string ...$directories): array
    {
        $classes = [];

        foreach (self::types(...$directories) as $type => $file) {
            if (!\class_exists($type) && !\interface_exists($type) && !\trait_exists($type)) {
                require_once $file;
            }

            $classes[] = self::reflect($type);
        }

        return $classes;
    }

    /** @return \ReflectionClass<object> */
    private static function reflect(string $type): \ReflectionClass
    {
        if (!\class_exists($type) && !\interface_exists($type) && !\trait_exists($type)) {
            self::fail($type . ' cannot be loaded.');
        }

        return new \ReflectionClass($type);
    }

    private static function shortName(string $type): string
    {
        return \substr((string) \strrchr('\\' . $type, '\\'), 1);
    }

    private static function snakeCase(string $name): string
    {
        return \strtolower((string) \preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $name));
    }

    /** @return list<string> one entry for each time the argument is given, empty unless a literal */
    private static function literalsGivenTo(string $argument, string $code): array
    {
        \preg_match_all('/\b' . $argument . ':(?!:)\s*(?:\'(?<literal>[^\']+)\')?/', $code, $matches);

        return $matches['literal'];
    }

    private static function codeWithoutComments(string $file): string
    {
        return \implode('', \array_map(
            static fn(\PhpToken $token): string => $token->is([\T_COMMENT, \T_DOC_COMMENT]) ? ' ' : $token->text,
            \PhpToken::tokenize((string) \file_get_contents($file)),
        ));
    }

    /** @return list<\ReflectionClass<covariant object>> */
    private static function exceptions(): array
    {
        return \array_values(\array_filter(
            self::classes('src'),
            static fn(\ReflectionClass $class): bool => $class->isSubclassOf(\Throwable::class),
        ));
    }

    /**
     * What a service no one aliases by an interface of ours may be named after.
     *
     * @param \ReflectionClass<object> $class
     *
     * @return list<string>
     */
    private static function namesOfNonSeam(\ReflectionClass $class): array
    {
        $names = [$class->getShortName()];

        foreach ($class->getInterfaces() as $interface) {
            // A vendor interface names its role between an `I` prefix or an `Interface` suffix.
            if (!\str_starts_with($interface->getName(), 'Ajajaj\\')) {
                $names[] = (string) \preg_replace('/^I(?=[A-Z])|Interface$/', '', $interface->getShortName());
            }
        }

        return $names;
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function thingsFor(array $names, string $module): array
    {
        $things = [];

        foreach ($names as $name) {
            $thing = self::snakeCase($name);
            $things[] = (string) \preg_replace('/^(' . $module . '|' . \rtrim($module, 's') . ')_/', '', $thing);
        }

        return $things;
    }

    /** @return array<mixed> */
    private static function yaml(string $file): array
    {
        $parsed = Yaml::parseFile(self::ROOT . '/config/' . $file, Yaml::PARSE_CUSTOM_TAGS | Yaml::PARSE_CONSTANT);
        self::assertIsArray($parsed);

        return $parsed;
    }

    /** @return array<string, mixed> */
    private static function services(string $file): array
    {
        $services = self::yaml($file)['services'] ?? null;
        self::assertIsArray($services);

        $byId = [];

        foreach ($services as $id => $definition) {
            $byId[(string) $id] = $definition;
        }

        return $byId;
    }

    /** @return list<string> every tag a configuration declares or collects by */
    private static function tagsIn(mixed $node): array
    {
        if ($node instanceof TaggedValue) {
            return $node->getTag() === 'tagged_iterator' && \is_string($node->getValue()) ? [$node->getValue()] : [];
        }

        if (!\is_array($node)) {
            return [];
        }

        $tags = [];

        foreach ($node as $key => $child) {
            if ($key === 'tags' && \is_array($child)) {
                foreach ($child as $tag) {
                    $name = \is_array($tag) ? ($tag['name'] ?? null) : $tag;

                    if (\is_string($name)) {
                        $tags[] = $name;
                    }
                }

                continue;
            }

            \array_push($tags, ...self::tagsIn($child));
        }

        return $tags;
    }
}
