<?php

declare(strict_types=1);

namespace Ajajaj\Worker;

use Symfony\Component\Config\Resource\ComposerResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Which state {@see StatelessResidentServicesPass} looks at: what the project configured under
 * `ajajaj_state_guard`, and otherwise its own code, meaning anything under `Ajajaj\` or in a
 * file outside `vendor/`.
 *
 * A property rule beats a class rule, which beats namespace and directory rules; among those
 * the longer namespace and the deeper directory win. See docs/worker-state-guard.md.
 */
readonly class StateGuardRules
{
    /** The leading dot keeps it out of the compiled container. */
    public const string PARAMETER = '.ajajaj.state_guard.rules';

    /**
     * Every map goes from a normalised name to whether the rule includes it.
     *
     * @param array<string, bool> $directories real paths ending in a separator
     * @param array<string, bool> $namespaces ending in a separator
     * @param array<string, bool> $classes
     * @param array<string, bool> $properties as `Class::$property`
     * @param list<string> $vendorDirectories
     */
    private function __construct(
        private array $directories,
        private array $namespaces,
        private array $classes,
        private array $properties,
        private array $vendorDirectories,
    ) {}

    public static function fromContainer(ContainerBuilder $container): self
    {
        // Through all(): phpstan-symfony answers has() and get() from the compiled test
        // container, as though every build had the same parameters.
        $parameters = $container->getParameterBag();
        $configured = $parameters->resolveValue($parameters->all()[self::PARAMETER] ?? []);
        $rules = ['directories' => [], 'namespaces' => [], 'classes' => [], 'properties' => []];
        $seen = null;

        foreach (['include' => true, 'exclude' => false] as $side => $included) {
            foreach (\array_keys($rules) as $kind) {
                foreach (self::entriesOf($configured, $side, $kind) as $entry) {
                    $rule = \sprintf('ajajaj_state_guard.%s.%s "%s"', $side, $kind, $entry);
                    $seen ??= self::classesTheGuardSees($container);
                    $name = match ($kind) {
                        'directories' => self::directory($container, $entry, $rule, $seen),
                        'namespaces' => self::namespacePrefix($entry, $rule, $seen),
                        'classes' => self::seenClass($container, $entry, $rule, $seen)->getName(),
                        'properties' => self::seenProperty($container, $entry, $rule, $seen),
                    };

                    if (($rules[$kind][$name] ?? $included) !== $included) {
                        throw new InvalidStateGuardRule(\sprintf(
                            'ajajaj_state_guard.*.%s lists "%s" under both include and exclude.',
                            $kind,
                            $entry,
                        ));
                    }

                    $rules[$kind][$name] = $included;
                }
            }
        }

        return new self(...$rules, vendorDirectories: \array_values((new ComposerResource())->getVendors()));
    }

    /**
     * @param \ReflectionClass<object> $service
     */
    public function covers(\ReflectionClass $service, \ReflectionProperty $property): bool
    {
        $declaringClass = $property->getDeclaringClass();

        for ($class = $service; $class !== false; $class = $class->getParentClass()) {
            $included = $this->properties[$class->getName() . '::$' . $property->getName()] ?? null;

            if ($included !== null) {
                return $included;
            }

            if ($class->getName() === $declaringClass->getName()) {
                break;
            }
        }

        // Both, for an inherited property: a library's state under a project's class cannot be
        // changed from there, and excluding a class takes out what it inherits too.
        return $this->coversClass($service) && $this->coversClass($declaringClass);
    }

    /**
     * @param \ReflectionClass<object> $class
     */
    private function coversClass(\ReflectionClass $class): bool
    {
        $included = $this->classes[$class->getName()] ?? null;

        if ($included !== null) {
            return $included;
        }

        $file = $class->getFileName();
        $byNamespace = $this->longestMatch($this->namespaces, $class->getName());
        $byDirectory = $file === false ? null : $this->longestMatch($this->directories, $file);

        if ($byNamespace !== null && $byDirectory !== null && $byNamespace[1] !== $byDirectory[1]) {
            throw new InvalidStateGuardRule(\sprintf(
                'ajajaj_state_guard: %s is %s by the namespace rule "%s" and %s by the directory rule '
                . '"%s". Neither is more specific, so add a class rule for it.',
                $class->getName(),
                $byNamespace[1] ? 'included' : 'excluded',
                $byNamespace[0],
                $byDirectory[1] ? 'included' : 'excluded',
                $byDirectory[0],
            ));
        }

        return $byNamespace[1] ?? $byDirectory[1] ?? $this->isOwnCode($class);
    }

    /**
     * @param \ReflectionClass<object> $class
     */
    private function isOwnCode(\ReflectionClass $class): bool
    {
        // By name as well, so that the core stays checked where it is installed as a package.
        if (\str_starts_with($class->getName(), 'Ajajaj\\')) {
            return true;
        }

        $file = $class->getFileName();

        // No file means PHP or an extension declares it.
        if ($file === false) {
            return false;
        }

        foreach ($this->vendorDirectories as $vendorDirectory) {
            if (\str_starts_with($file, $vendorDirectory . \DIRECTORY_SEPARATOR)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, bool> $rules
     *
     * @return array{string, bool}|null the matching prefix and whether it includes
     */
    private function longestMatch(array $rules, string $subject): ?array
    {
        $match = null;

        foreach ($rules as $prefix => $included) {
            if (\str_starts_with($subject, $prefix) && \strlen($prefix) > \strlen($match[0] ?? '')) {
                $match = [$prefix, $included];
            }
        }

        return $match;
    }

    /**
     * @return list<string>
     */
    private static function entriesOf(mixed $configured, string $side, string $kind): array
    {
        $entries = [];
        $values = \is_array($configured) && \is_array($configured[$side] ?? null) ? $configured[$side][$kind] ?? [] : [];

        foreach (\is_array($values) ? $values : [$values] as $value) {
            if (!\is_string($value)) {
                throw new InvalidStateGuardRule(\sprintf(
                    'ajajaj_state_guard.%s.%s takes strings, got %s.',
                    $side,
                    $kind,
                    \get_debug_type($value),
                ));
            }

            $entries[] = $value;
        }

        return $entries;
    }

    /**
     * Every class a service has, and its parents. A rule reaching none of them would do
     * nothing, so a misspelled include would leave code unchecked without a word.
     *
     * @see StatelessResidentServicesPass::offenceIn() repeats which definitions are looked at
     *
     * @return array<string, string|false> each class name and its file
     */
    private static function classesTheGuardSees(ContainerBuilder $container): array
    {
        $seen = [];

        foreach ($container->getDefinitions() as $definition) {
            $class = $definition->getClass();

            // An abstract definition may stand for an excluded file, which must not be loaded.
            if ($definition->isAbstract() || $definition->isSynthetic() || $class === null) {
                continue;
            }

            for (
                $reflection = $container->getReflectionClass($class, false) ?? false;
                $reflection !== false;
                $reflection = $reflection->getParentClass()
            ) {
                $seen[$reflection->getName()] = $reflection->getFileName();
            }
        }

        return $seen;
    }

    /**
     * @param array<string, string|false> $seen
     */
    private static function directory(ContainerBuilder $container, string $entry, string $rule, array $seen): string
    {
        $path = $entry;

        if (!\str_starts_with($path, '/')) {
            $projectDirectory = $container->getParameterBag()->all()['kernel.project_dir'];
            \assert(\is_string($projectDirectory));
            $path = $projectDirectory . '/' . $path;
        }

        $realPath = \realpath($path);

        if ($realPath === false || !\is_dir($realPath)) {
            self::refuse($rule, 'names no such directory');
        }

        $prefix = $realPath . \DIRECTORY_SEPARATOR;

        foreach ($seen as $file) {
            if ($file !== false && \str_starts_with($file, $prefix)) {
                return $prefix;
            }
        }

        self::refuse($rule, 'names a directory holding no registered class and no parent of one');
    }

    /**
     * @param array<string, string|false> $seen
     */
    private static function namespacePrefix(string $entry, string $rule, array $seen): string
    {
        $prefix = \trim($entry, '\\') . '\\';

        foreach (\array_keys($seen) as $class) {
            if (\str_starts_with($class, $prefix)) {
                return $prefix;
            }
        }

        self::refuse($rule, 'names a namespace holding no registered class and no parent of one');
    }

    /**
     * @param array<string, string|false> $seen
     *
     * @return \ReflectionClass<object>
     */
    private static function seenClass(
        ContainerBuilder $container,
        string $entry,
        string $rule,
        array $seen,
    ): \ReflectionClass {
        $reflection = $container->getReflectionClass(\ltrim($entry, '\\'), false);

        if ($reflection === null) {
            self::refuse($rule, 'names no such class');
        }

        // Neither would have an effect: a trait's properties count as the using class's own.
        if ($reflection->isInterface() || $reflection->isTrait()) {
            self::refuse($rule, 'names an interface or a trait, not a class');
        }

        if (!\array_key_exists($reflection->getName(), $seen)) {
            self::refuse($rule, 'names a class the guard never looks at: the container registers neither it nor a child of it');
        }

        return $reflection;
    }

    /**
     * @param array<string, string|false> $seen
     */
    private static function seenProperty(ContainerBuilder $container, string $entry, string $rule, array $seen): string
    {
        $parts = \explode('::', $entry);

        if (\count($parts) !== 2) {
            self::refuse($rule, 'is not written as Class::$property');
        }

        $class = self::seenClass($container, $parts[0], $rule, $seen);
        $property = \ltrim($parts[1], '$');

        // Asked of every parent too: a child does not report its parent's private properties.
        for ($holder = $class; $holder !== false; $holder = $holder->getParentClass()) {
            if ($holder->hasProperty($property)) {
                return $class->getName() . '::$' . $property;
            }
        }

        self::refuse($rule, 'names no such property');
    }

    private static function refuse(string $rule, string $reason): never
    {
        throw new InvalidStateGuardRule(\sprintf(
            'The rule %s %s. A rule for code that only some environments have belongs under when@<env>.',
            $rule,
            $reason,
        ));
    }
}
