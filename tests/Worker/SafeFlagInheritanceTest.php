<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Worker;

use Ajajaj\Worker\Exceptions\ChildOfSafeClassNotFlagged;
use Ajajaj\Worker\Exceptions\ServiceKeepsUnsafeState;
use Ajajaj\Worker\Exceptions\StateGuardRuleInvalid;
use Ajajaj\Worker\StateGuardRules;
use Ajajaj\Worker\WorkerStateGuardPass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * What a class flagged safe hands down: a question every class below it has to answer, and,
 * to one that answers "not safe", only what that class cannot change.
 */
class SafeFlagInheritanceTest extends TestCase
{
    use DeclaresTemporaryClasses;

    private const string SAFE = '#[\\Ajajaj\\Worker\\SafeToKeepBetweenRequests]';

    private const string NOT_SAFE = '#[\\Ajajaj\\Worker\\NotSafeToKeepBetweenRequests]';

    private const string PRIVATE_STATE = '{ private ?string $parentPrivate = null;'
        . ' private static ?string $parentPrivateStatic = null; }';

    private const string STATE_OF_EVERY_VISIBILITY = '{ private ?string $parentPrivate = null;'
        . ' private static ?string $parentPrivateStatic = null;'
        . ' protected ?string $parentProtected = null;'
        . ' protected static ?string $parentProtectedStatic = null;'
        . ' public ?string $parentPublic = null; }';

    #[Test]
    public function a_class_below_a_safe_one_has_to_be_flagged_too(): void
    {
        $parent = $this->declareClass('Core', self::PRIVATE_STATE, attributes: self::SAFE);
        $child = $this->declareClass('Shop', 'extends Core {}');

        $question = $this->questionAbout($child);

        self::assertStringContainsString($child . ' extends ' . $parent, $question);
        self::assertStringContainsString('#[Ajajaj\\Worker\\SafeToKeepBetweenRequests]', $question);
        self::assertStringContainsString('#[Ajajaj\\Worker\\NotSafeToKeepBetweenRequests]', $question);
        self::assertStringContainsString('not_safe_to_keep_between_requests', $question);
    }

    #[Test]
    public function it_has_to_be_flagged_even_where_no_state_exists(): void
    {
        $this->declareClass('Core', '{}', attributes: self::SAFE);

        $this->questionAbout($this->declareClass('Shop', 'extends Core {}'));
    }

    #[Test]
    public function every_unflagged_class_below_a_safe_one_is_asked_once(): void
    {
        $this->declareClass('Core', '{}', attributes: self::SAFE);
        $middle = $this->declareClass('Middle', 'extends Core {}');
        $leaf = $this->declareClass('Leaf', 'extends Middle {}');
        $container = $this->containerWith($leaf);
        $container->register('ajajaj.test.middle', $middle)->setPublic(true);

        $question = $this->refusalBy($container, ChildOfSafeClassNotFlagged::class);

        self::assertSame(1, \substr_count($question, $middle . ' extends '));
        self::assertSame(1, \substr_count($question, $leaf . ' extends '));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function flags(): iterable
    {
        yield 'safe' => [self::SAFE];
        yield 'not safe' => [self::NOT_SAFE];
    }

    #[Test]
    #[DataProvider('flags')]
    public function a_flag_further_down_does_not_answer_for_an_unflagged_class(string $flagOfTheLeaf): void
    {
        $this->declareClass('Core', '{}', attributes: self::SAFE);
        $middle = $this->declareClass('Middle', 'extends Core {}');
        $leaf = $this->declareClass('Leaf', 'extends Middle {}', attributes: $flagOfTheLeaf);

        $question = $this->questionAbout($leaf);

        self::assertStringContainsString($middle . ' extends ', $question);
        self::assertStringNotContainsString($leaf . ' extends ', $question);
    }

    #[Test]
    public function it_is_asked_even_of_a_class_nothing_fetches(): void
    {
        $this->declareClass('Core', '{}', attributes: self::SAFE);
        $child = $this->declareClass('Shop', 'extends Core {}');
        $container = new ContainerBuilder();
        $container->register('ajajaj.test.unused', $child)->setShared(false);

        $this->refusalBy($container, ChildOfSafeClassNotFlagged::class);
    }

    #[Test]
    public function a_class_flagged_safe_too_keeps_everything(): void
    {
        $this->declareClass('Core', self::STATE_OF_EVERY_VISIBILITY, attributes: self::SAFE);

        $this->assertAccepted($this->declareClass(
            'Shop',
            'extends Core { public ?string $addedByChild = null; }',
            attributes: self::SAFE,
        ));
    }

    #[Test]
    public function a_not_safe_class_is_checked_for_what_it_can_change(): void
    {
        $this->declareClass('Core', self::STATE_OF_EVERY_VISIBILITY, attributes: self::SAFE);
        $child = $this->declareClass(
            'Shop',
            'extends Core { private ?string $addedByChild = null; }',
            attributes: self::NOT_SAFE,
        );

        $refusal = $this->stateRefusalOf($child);

        self::assertStringContainsString('addedByChild', $refusal);
        self::assertStringContainsString('parentProtected (from ', $refusal);
        self::assertStringContainsString('static parentProtectedStatic', $refusal);
        self::assertStringContainsString('parentPublic', $refusal);
        self::assertStringNotContainsString('parentPrivate', $refusal);
    }

    #[Test]
    public function a_safe_parents_private_state_stays_safe_under_a_not_safe_child(): void
    {
        $this->declareClass('Core', self::PRIVATE_STATE, attributes: self::SAFE);

        $this->assertAccepted($this->declareClass('Shop', 'extends Core {}', attributes: self::NOT_SAFE));
    }

    #[Test]
    public function what_a_safe_class_inherits_privately_stays_safe_too(): void
    {
        $this->declareClass('Base', self::PRIVATE_STATE);
        $this->declareClass('Core', 'extends Base {}', attributes: self::SAFE);

        $this->assertAccepted($this->declareClass('Shop', 'extends Core {}', attributes: self::NOT_SAFE));
    }

    #[Test]
    public function a_class_below_a_not_safe_one_needs_no_flag(): void
    {
        $this->declareClass('Core', self::PRIVATE_STATE, attributes: self::SAFE);
        $this->declareClass('Shop', 'extends Core {}', attributes: self::NOT_SAFE);

        $this->assertAccepted($this->declareClass('Leaf', 'extends Shop {}'));
    }

    #[Test]
    public function below_a_not_safe_class_the_parents_flag_stays_broken(): void
    {
        $this->declareClass('Core', self::STATE_OF_EVERY_VISIBILITY, attributes: self::SAFE);
        $this->declareClass('Shop', 'extends Core {}', attributes: self::NOT_SAFE);

        $refusal = $this->stateRefusalOf($this->declareClass('Leaf', 'extends Shop {}'));

        self::assertStringContainsString('parentProtected', $refusal);
        self::assertStringNotContainsString('parentPrivate', $refusal);
    }

    #[Test]
    public function flagging_safe_again_keeps_everything_again(): void
    {
        $this->declareClass('Core', self::STATE_OF_EVERY_VISIBILITY, attributes: self::SAFE);
        $this->declareClass('Shop', 'extends Core {}', attributes: self::NOT_SAFE);

        $this->assertAccepted($this->declareClass('Leaf', 'extends Shop {}', attributes: self::SAFE));
    }

    /**
     * The flag on a class is what `not safe` negates. A mark on one property is its own decision.
     */
    #[Test]
    public function a_mark_on_a_property_still_goes_with_the_property(): void
    {
        $this->declareClass(
            'Core',
            '{ ' . self::SAFE . ' protected ?string $markedByItself = null;'
            . ' protected ?string $unmarked = null; }',
            attributes: self::SAFE,
        );

        $refusal = $this->stateRefusalOf($this->declareClass('Shop', 'extends Core {}', attributes: self::NOT_SAFE));

        self::assertStringContainsString('unmarked', $refusal);
        self::assertStringNotContainsString('markedByItself', $refusal);
    }

    #[Test]
    public function not_safe_with_no_safe_parent_is_checked_as_any_class(): void
    {
        $class = $this->declareClass('Shop', '{ private ?string $own = null; }', attributes: self::NOT_SAFE);

        self::assertStringContainsString('own', $this->stateRefusalOf($class));
    }

    #[Test]
    public function a_class_flagged_both_ways_stops_the_build(): void
    {
        $class = $this->declareClass('Shop', '{}', attributes: self::SAFE . "\n" . self::NOT_SAFE);

        $refusal = $this->refusalBy($this->containerWith($class), StateGuardRuleInvalid::class);

        self::assertStringContainsString($class, $refusal);
    }

    #[Test]
    public function a_directory_can_flag_the_classes_in_it_safe(): void
    {
        $this->declareClass('Core', '{}', attributes: self::SAFE);
        $child = $this->declareClass('Shop', 'extends Core { public ?string $own = null; }', 'plugin');

        $this->assertAccepted($child, ['safe_to_keep_between_requests' => ['directories' => ['plugin']]]);
    }

    #[Test]
    public function a_directory_can_flag_the_classes_in_it_not_safe(): void
    {
        $this->declareClass('Core', self::PRIVATE_STATE, attributes: self::SAFE);
        $child = $this->declareClass('Shop', 'extends Core {}', 'plugin');

        $this->assertAccepted($child, ['not_safe_to_keep_between_requests' => ['directories' => ['plugin']]]);
    }

    #[Test]
    public function a_namespace_can_flag_classes(): void
    {
        $this->declareClass('Core', self::PRIVATE_STATE, attributes: self::SAFE);
        $child = $this->declareClass('Plugin\\Shop', 'extends \\' . $this->temporaryNamespace() . '\\Core {}');

        $this->assertAccepted($child, [
            'not_safe_to_keep_between_requests' => ['namespaces' => [$this->temporaryNamespace() . '\\Plugin']],
        ]);
    }

    #[Test]
    public function a_class_flagged_safe_by_config_asks_its_children(): void
    {
        $parent = $this->declareClass('Core', '{}');
        $child = $this->declareClass('Shop', 'extends Core {}');

        $question = $this->refusalBy(
            $this->containerWith($child, ['safe_to_keep_between_requests' => ['classes' => [$parent]]]),
            ChildOfSafeClassNotFlagged::class,
        );

        self::assertStringContainsString($child . ' extends ' . $parent, $question);
    }

    #[Test]
    public function the_attribute_outweighs_a_directory_flag(): void
    {
        $this->declareClass('Core', self::PRIVATE_STATE, attributes: self::SAFE);
        $child = $this->declareClass(
            'Shop',
            'extends Core { public ?string $own = null; }',
            'plugin',
            self::NOT_SAFE,
        );

        $refusal = $this->stateRefusalOf($child, ['safe_to_keep_between_requests' => ['directories' => ['plugin']]]);

        self::assertStringContainsString('own', $refusal);
        self::assertStringNotContainsString('parentPrivate', $refusal);
    }

    #[Test]
    public function a_class_rule_outweighs_a_directory_flag(): void
    {
        $this->declareClass('Core', self::PRIVATE_STATE, attributes: self::SAFE);
        $child = $this->declareClass('Shop', 'extends Core { public ?string $own = null; }', 'plugin');

        $refusal = $this->stateRefusalOf($child, [
            'safe_to_keep_between_requests' => ['directories' => ['plugin']],
            'not_safe_to_keep_between_requests' => ['classes' => [$child]],
        ]);

        self::assertStringContainsString('own', $refusal);
        self::assertStringNotContainsString('parentPrivate', $refusal);
    }

    #[Test]
    public function the_longer_namespace_decides_the_flag(): void
    {
        $this->declareClass('Core', '{}', attributes: self::SAFE);
        $child = $this->declareClass(
            'Plugin\\Shop',
            'extends \\' . $this->temporaryNamespace() . '\\Core { public ?string $own = null; }',
        );

        $this->assertAccepted($child, [
            'safe_to_keep_between_requests' => ['namespaces' => [$this->temporaryNamespace() . '\\Plugin']],
            'not_safe_to_keep_between_requests' => ['namespaces' => [$this->temporaryNamespace()]],
        ]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function contradictions(): iterable
    {
        yield 'attribute safe, class rule not safe' => [self::SAFE, 'not_safe_to_keep_between_requests'];
        yield 'attribute not safe, class rule safe' => [self::NOT_SAFE, 'safe_to_keep_between_requests'];
    }

    /**
     * Either side winning would overrule what someone wrote about this very class, unseen.
     */
    #[Test]
    #[DataProvider('contradictions')]
    public function a_class_rule_against_the_attribute_stops_the_build(string $attribute, string $side): void
    {
        $class = $this->declareClass('Shop', '{}', attributes: $attribute);

        $refusal = $this->refusalBy(
            $this->containerWith($class, [$side => ['classes' => [$class]]]),
            StateGuardRuleInvalid::class,
        );

        self::assertStringContainsString($side . '.classes', $refusal);
    }

    #[Test]
    public function a_class_rule_repeating_the_attribute_is_fine(): void
    {
        $class = $this->declareClass('Shop', '{ public ?string $own = null; }', attributes: self::SAFE);

        $this->assertAccepted($class, ['safe_to_keep_between_requests' => ['classes' => [$class]]]);
    }

    #[Test]
    public function an_entry_flagged_both_ways_stops_the_build(): void
    {
        $class = $this->declareClass('Shop', '{}');

        $refusal = $this->refusalBy(
            $this->containerWith($class, [
                'safe_to_keep_between_requests' => ['classes' => [$class]],
                'not_safe_to_keep_between_requests' => ['classes' => ['\\' . $class]],
            ]),
            StateGuardRuleInvalid::class,
        );

        self::assertStringContainsString('both safe_to_keep_between_requests and not_safe_to_keep_between_requests', $refusal);
    }

    #[Test]
    public function flags_by_namespace_and_directory_that_disagree_stop_the_build(): void
    {
        $class = $this->declareClass('Shop', '{}', 'plugin');

        $refusal = $this->refusalBy(
            $this->containerWith($class, [
                'safe_to_keep_between_requests' => ['namespaces' => [$this->temporaryNamespace()]],
                'not_safe_to_keep_between_requests' => ['directories' => ['plugin']],
            ]),
            StateGuardRuleInvalid::class,
        );

        self::assertStringContainsString('add a class rule', $refusal);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function flagsNamingNothing(): iterable
    {
        foreach (['safe_to_keep_between_requests', 'not_safe_to_keep_between_requests'] as $side) {
            yield $side . ', a missing directory' => [$side, 'directories', 'no-such-plugin', '/no such directory/'];
            yield $side . ', an unknown class' => [$side, 'classes', 'Acme\\NoSuchClass', '/no such class/'];
            yield $side . ', an empty namespace' => [$side, 'namespaces', 'Acme\\NoSuchNamespace', '/no registered class/'];
        }
    }

    #[Test]
    #[DataProvider('flagsNamingNothing')]
    public function a_flag_that_names_nothing_stops_the_build(
        string $side,
        string $kind,
        string $entry,
        string $reason,
    ): void {
        $refusal = $this->refusalBy(
            $this->containerWith($this->declareClass('Shop', '{}'), [$side => [$kind => [$entry]]]),
            StateGuardRuleInvalid::class,
        );

        self::assertMatchesRegularExpression($reason, $refusal);
        self::assertStringContainsString($side . '.' . $kind, $refusal);
    }

    #[Test]
    public function a_class_the_guard_is_told_to_leave_out_is_not_asked(): void
    {
        $this->declareClass('Core', '{}', attributes: self::SAFE);
        $child = $this->declareClass('Shop', 'extends Core { public ?string $own = null; }');

        $this->assertAccepted($child, ['exclude' => ['classes' => [$child]]]);
    }

    #[Test]
    public function a_library_class_is_not_asked(): void
    {
        $this->assertAccepted(
            FrozenParameterBag::class,
            ['safe_to_keep_between_requests' => ['classes' => [ParameterBag::class]]],
        );
    }

    #[Test]
    public function a_project_class_is_asked_through_an_unflagged_library_class(): void
    {
        $child = $this->declareClass('ShopBag', 'extends \\' . FrozenParameterBag::class . ' {}');

        $question = $this->refusalBy(
            $this->containerWith($child, ['safe_to_keep_between_requests' => ['classes' => [ParameterBag::class]]]),
            ChildOfSafeClassNotFlagged::class,
        );

        self::assertStringContainsString($child . ' extends ' . ParameterBag::class, $question);
    }

    /**
     * @param array<string, array<string, list<string>>> $configuration
     */
    private function containerWith(string $class, array $configuration = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', $this->temporaryProject());
        $container->setParameter(StateGuardRules::PARAMETER, $configuration);
        $container->register('ajajaj.test.subject', $class)->setPublic(true);

        return $container;
    }

    /**
     * @param array<string, array<string, list<string>>> $configuration
     */
    private function assertAccepted(string $class, array $configuration = []): void
    {
        (new WorkerStateGuardPass())->process($this->containerWith($class, $configuration));

        $this->addToAssertionCount(1);
    }

    /**
     * @param array<string, array<string, list<string>>> $configuration
     */
    private function stateRefusalOf(string $class, array $configuration = []): string
    {
        return $this->refusalBy($this->containerWith($class, $configuration), ServiceKeepsUnsafeState::class);
    }

    private function questionAbout(string $class): string
    {
        return $this->refusalBy($this->containerWith($class), ChildOfSafeClassNotFlagged::class);
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    private function refusalBy(ContainerBuilder $container, string $expected): string
    {
        try {
            (new WorkerStateGuardPass())->process($container);
        } catch (\Throwable $refusal) {
            self::assertSame($expected, $refusal::class, $refusal->getMessage());

            return $refusal->getMessage();
        }

        self::fail(\sprintf('Expected the pass to throw %s.', $expected));
    }
}
