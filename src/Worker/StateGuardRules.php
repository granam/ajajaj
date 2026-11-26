<?php

declare(strict_types=1);

namespace Ajajaj\Worker;

use Ajajaj\Worker\Exceptions\StateGuardRuleInvalid;
use Symfony\Component\Config\Resource\ComposerResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * What {@see WorkerStateGuardPass} looks at, by default anything under `Ajajaj\` or in
 * a file outside `vendor/`, and which classes are flagged, by attribute or `ajajaj_state_guard`.
 * The more specific rule wins; docs/worker-state-guard.md has the order.
 */
readonly class StateGuardRules
{
    public const string PARAMETER = '.ajajaj.worker.state_guard_rules';

    private const array REACH_SIDES = ['include' => true, 'exclude' => false];

    private const array FLAG_SIDES = [
        'safe_to_keep_between_requests' => true,
        'not_safe_to_keep_between_requests' => false,
    ];

    private const array PLACES = ['directories', 'namespaces', 'classes'];

    /**
     * Every map goes from a normalised name to what its side says: a directory is a real path
     * ending in a separator, a namespace ends in one, a property is `Class::$property`.
     *
     * @param array<string, array<string, bool>> $reach by kind, whether the rule includes
     * @param array<string, array<string, bool>> $flags by kind, whether the rule flags safe
     * @param list<string> $vendorDirectories
     */
    private function __construct(
        private array $reach,
        private array $flags,
        private array $vendorDirectories,
    ) {}

    public static function fromContainer(ContainerBuilder $container): self
    {
        // Through all(): phpstan-symfony answers has() and get() from the compiled test
        // container, as though every build had the same parameters.
        $parameters = $container->getParameterBag();
        $configured = $parameters->resolveValue($parameters->all()[self::PARAMETER] ?? []);
        $seen = null;

        return new self(
            self::read($container, $configured, self::REACH_SIDES, [...self::PLACES, 'properties'], $seen),
            self::read($container, $configured, self::FLAG_SIDES, self::PLACES, $seen),
            \array_values((new ComposerResource())->getVendors()),
        );
    }

    /**
     * The class of a definition the guard looks at, or null for one it does not.
     *
     * @return \ReflectionClass<object>|null
     */
    public static function classOf(ContainerBuilder $container, Definition $definition): ?\ReflectionClass
    {
        $class = $definition->getClass();

        // An abstract definition may stand for an excluded file, which must not be loaded.
        if ($definition->isAbstract() || $definition->isSynthetic() || $class === null) {
            return null;
        }

        // Tolerates a class whose parent is not installed (a fixture without the dev packages),
        // which loading directly, as class_exists() does, turns into a fatal error.
        return $container->getReflectionClass($class, false);
    }

    /**
     * @param \ReflectionClass<object> $service
     */
    public function covers(\ReflectionClass $service, \ReflectionProperty $property): bool
    {
        $declaringClass = $property->getDeclaringClass();
        $included = null;

        foreach (self::lineage($service, $declaringClass) as $class) {
            // Its own property of that name hides a private one: rules from here down meant it.
            if ($property->isPrivate() && self::declaresNamesake($class, $property)) {
                $included = null;
            } else {
                $included ??= $this->reach['properties'][$class->getName() . '::$' . $property->getName()] ?? null;
            }
        }

        if ($included !== null) {
            return $included;
        }

        // Both, for an inherited property: a library's state under a project's class cannot be
        // changed from there, and excluding a class takes out what it inherits too.
        return $this->coversClass($service) && $this->coversClass($declaringClass);
    }

    /**
     * Whether the class declares another property under the name of `$property`.
     *
     * @param \ReflectionClass<object> $class
     */
    private static function declaresNamesake(\ReflectionClass $class, \ReflectionProperty $property): bool
    {
        return $class->getName() !== $property->getDeclaringClass()->getName()
            && $class->hasProperty($property->getName())
            && $class->getProperty($property->getName())->getDeclaringClass()->getName() === $class->getName();
    }

    /**
     * A class flagged safe keeps everything it has. Without that flag on the service's own
     * class, only what it has no access to stays safe: a private property that a class on the
     * way up to its declarer is flagged safe for.
     *
     * @param \ReflectionClass<object> $service
     */
    public function keptByAFlag(\ReflectionClass $service, \ReflectionProperty $property): bool
    {
        if (!$property->isPrivate()) {
            return $this->flagOf($service) === true;
        }

        foreach (self::lineage($service, $property->getDeclaringClass()) as $class) {
            if ($this->flagOf($class) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the nearest flagged class above `$class` when its flag says safe and `$class`,
     * which the guard looks at, has no flag of its own; otherwise null.
     *
     * @param \ReflectionClass<object> $class
     *
     * @return \ReflectionClass<object>|null
     */
    public function safeClassAwaitingAFlagFrom(\ReflectionClass $class): ?\ReflectionClass
    {
        if ($this->flagOf($class) !== null) {
            return null;
        }

        for ($parent = $class->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
            $flaggedSafe = $this->flagOf($parent);

            if ($flaggedSafe !== null) {
                return $flaggedSafe && $this->coversClass($class) ? $parent : null;
            }
        }

        return null;
    }

    /**
     * Whether the class is flagged safe, flagged not safe, or, as null, not flagged.
     *
     * @param \ReflectionClass<object> $class
     */
    private function flagOf(\ReflectionClass $class): ?bool
    {
        $byClassRule = $this->flags['classes'][$class->getName()] ?? null;
        $byAttribute = $this->attributeFlagOf($class);

        // Either one winning would overrule, unseen, what someone said about this very class.
        if ($byClassRule !== null && $byAttribute !== null && $byClassRule !== $byAttribute) {
            throw new StateGuardRuleInvalid(\sprintf(
                'The rule ajajaj_state_guard.%s.classes "%s" contradicts the attribute on that class.',
                \array_search($byClassRule, self::FLAG_SIDES, true),
                $class->getName(),
            ));
        }

        return $byClassRule
            ?? $byAttribute
            ?? $this->byPlace($this->flags, $class, 'flagged safe', 'flagged not safe');
    }

    /**
     * @param \ReflectionClass<object> $class
     */
    private function attributeFlagOf(\ReflectionClass $class): ?bool
    {
        $safe = $class->getAttributes(SafeToKeepBetweenRequests::class) !== [];
        $notSafe = $class->getAttributes(NotSafeToKeepBetweenRequests::class) !== [];

        if ($safe && $notSafe) {
            throw new StateGuardRuleInvalid(\sprintf(
                '%s is marked both #[%s] and #[%s].',
                $class->getName(),
                SafeToKeepBetweenRequests::class,
                NotSafeToKeepBetweenRequests::class,
            ));
        }

        return $safe || $notSafe ? $safe : null;
    }

    /**
     * @param \ReflectionClass<object> $class
     */
    private function coversClass(\ReflectionClass $class): bool
    {
        return $this->reach['classes'][$class->getName()]
            ?? $this->byPlace($this->reach, $class, 'included', 'excluded')
            ?? $this->isOwnCode($class);
    }

    /**
     * What namespace and directory rules say about a class, or null when none reaches it.
     *
     * @param array<string, array<string, bool>> $rules
     * @param \ReflectionClass<object> $class
     */
    private function byPlace(array $rules, \ReflectionClass $class, string $ifTrue, string $ifFalse): ?bool
    {
        $file = $class->getFileName();
        $byNamespace = $this->longestMatch($rules['namespaces'], $class->getName());
        $byDirectory = $file === false ? null : $this->longestMatch($rules['directories'], $file);

        if ($byNamespace !== null && $byDirectory !== null && $byNamespace[1] !== $byDirectory[1]) {
            throw new StateGuardRuleInvalid(\sprintf(
                'ajajaj_state_guard: %s is %s by the namespace rule "%s" and %s by the directory rule '
                . '"%s". Neither is more specific, so add a class rule for it.',
                $class->getName(),
                $byNamespace[1] ? $ifTrue : $ifFalse,
                $byNamespace[0],
                $byDirectory[1] ? $ifTrue : $ifFalse,
                $byDirectory[0],
            ));
        }

        return $byNamespace[1] ?? $byDirectory[1] ?? null;
    }

    /**
     * @param \ReflectionClass<object> $from
     * @param \ReflectionClass<object> $upTo `$from` or one of its parents
     *
     * @return \Generator<int, \ReflectionClass<object>> both ends included
     */
    private static function lineage(\ReflectionClass $from, \ReflectionClass $upTo): \Generator
    {
        for ($class = $from; $class !== false; $class = $class->getParentClass()) {
            yield $class;

            if ($class->getName() === $upTo->getName()) {
                return;
            }
        }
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
                throw new StateGuardRuleInvalid(\sprintf(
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
     * The rules written under one pair of sides, such as `include` and `exclude`.
     *
     * @param array<string, bool> $sides
     * @param list<string> $kinds
     * @param array<string, string|false>|null $seen filled on first use
     *
     * @return array<string, array<string, bool>>
     */
    private static function read(
        ContainerBuilder $container,
        mixed $configured,
        array $sides,
        array $kinds,
        ?array &$seen,
    ): array {
        $rules = \array_fill_keys($kinds, []);

        foreach ($sides as $side => $says) {
            foreach ($kinds as $kind) {
                foreach (self::entriesOf($configured, $side, $kind) as $entry) {
                    $rule = \sprintf('ajajaj_state_guard.%s.%s "%s"', $side, $kind, $entry);
                    $seen ??= self::classesTheGuardSees($container);
                    $name = match ($kind) {
                        'directories' => self::directory($container, $entry, $rule, $seen),
                        'namespaces' => self::namespacePrefix($entry, $rule, $seen),
                        'classes' => self::seenClass($container, $entry, $rule, $seen)->getName(),
                        'properties' => self::seenProperty($container, $entry, $rule, $seen),
                        default => throw new \LogicException(\sprintf('Unknown kind of rule "%s".', $kind)),
                    };

                    if (($rules[$kind][$name] ?? $says) !== $says) {
                        throw new StateGuardRuleInvalid(\sprintf(
                            'ajajaj_state_guard.*.%s lists "%s" under both %s.',
                            $kind,
                            $entry,
                            \implode(' and ', \array_keys($sides)),
                        ));
                    }

                    $rules[$kind][$name] = $says;
                }
            }
        }

        return $rules;
    }

    /**
     * Every class a service has, and its parents. A rule reaching none of them would do
     * nothing, so a misspelled include would leave code unchecked without a word.
     *
     * @return array<string, string|false> each class name and its file
     */
    private static function classesTheGuardSees(ContainerBuilder $container): array
    {
        $seen = [];

        foreach ($container->getDefinitions() as $definition) {
            for (
                $reflection = self::classOf($container, $definition) ?? false;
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
        throw new StateGuardRuleInvalid(\sprintf(
            'The rule %s %s. A rule for code that only some environments have belongs under when@<env>.',
            $rule,
            $reason,
        ));
    }
}
