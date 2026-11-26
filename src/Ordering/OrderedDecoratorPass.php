<?php

declare(strict_types=1);

namespace Ajajaj\Ordering;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lets decorators order themselves by name, and writes the integers Symfony wants.
 *
 * The same trade the pipeline already makes: relative in, definite order out. The numbers do
 * not go away — Symfony's DecoratorServicePass sorts by them and we do not replace it — they
 * stop being written by hand, which is what docs/listener-ordering.md objects to. An author
 * declaring `after: problem_schema` is not guessing a number against decorators they cannot
 * see, and the constraint is checked rather than hoped for.
 *
 * Decoration is where getting this wrong costs most. A listener ordered wrongly usually still
 * runs; a decorator ordered wrongly can silently *discard* another's work, because each one
 * rebuilds and returns the object it was handed. The symptom is a missing member in a
 * generated document, which nothing fails on unless someone thought to assert it.
 *
 * Constraints are read from a tag rather than from PHP, because decoration is configured in
 * YAML: `decorates:` is a property of the definition, not of the class, so a class attribute
 * would put a service's position somewhere its decoration is not. The tag keeps both in one
 * block a reader can take in at once.
 */
class OrderedDecoratorPass implements CompilerPassInterface
{
    public const string TAG = 'ajajaj.ordering.decorator';

    /**
     * The gap between emitted priorities.
     *
     * Room for a decorator that has to be slotted in by hand — a vendor bundle's, which
     * cannot carry our tag — without renumbering ours. Deliberately not 1: consecutive
     * integers would make that the very renumbering exercise this mechanism exists to end.
     */
    private const int STEP = 10;

    public function process(ContainerBuilder $container): void
    {
        $byDecoratedService = [];

        foreach ($container->findTaggedServiceIds(self::TAG) as $serviceId => $tags) {
            $decorated = $this->decoratedServiceOf($container, $serviceId);

            // One definition decorates once, so it holds one position and a second tag is a
            // contradiction rather than an addition. Refused rather than resolved by
            // last-wins, which is what writing both would silently do: each declaration sets
            // decoration_priority on the same definition, so the earlier position is
            // overwritten — and the survivor may be the one whose constraints put the service
            // at the opposite end of the chain from where its other tag asked.
            if (\count($tags) > 1) {
                throw new \LogicException(\sprintf(
                    'The service "%s" carries the "%s" tag %d times. A decorator holds one '
                    . 'position in one chain, so it declares one name: the second tag could '
                    . 'only overwrite the first.',
                    $serviceId,
                    self::TAG,
                    \count($tags),
                ));
            }

            foreach ($tags as $tag) {
                $byDecoratedService[$decorated][] = $this->declarationOf($serviceId, $tag);
            }
        }

        foreach ($byDecoratedService as $decorated => $declarations) {
            $this->applyOrder($container, $decorated, $declarations);
        }
    }

    /**
     * @param list<OrderedDecorator> $declarations
     */
    private function applyOrder(ContainerBuilder $container, string $decorated, array $declarations): void
    {
        $resolver = new RelativeOrderResolver(
            // A name nothing declares is a typo, not an uninstalled plugin: every decorator of
            // one service is compiled into one container, so the whole set is visible here.
            // Ignoring it would restore exactly the silent arbitrary order this replaces.
            UnknownTargetPolicy::Refuse,
            \sprintf('Decorators of "%s"', $decorated),
        );

        // Dependencies first, so the head of the list is the decorator whose work happens
        // first — the innermost. Symfony wraps the highest decoration_priority first, so the
        // numbers descend along the list. Verified against DecoratorServicePass rather than
        // inferred from the option's name, which says nothing about which end is which.
        $priority = \count($declarations) * self::STEP;

        foreach ($resolver->order($declarations) as $declaration) {
            \assert($declaration instanceof OrderedDecorator);

            $definition = $container->getDefinition($declaration->serviceId);
            $decoration = $definition->getDecoratedService();
            \assert($decoration !== null);

            $definition->setDecoratedService(
                $decoration[0],
                $decoration[1],
                $priority,
                $decoration[3] ?? ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE,
            );

            $priority -= self::STEP;
        }
    }

    /**
     * A tagged service that does not decorate anything fails the build, rather than being
     * skipped: the tag's only effect is to order a decoration, so carrying it without one is
     * a statement that cannot be true, and silently dropping it would leave the author's
     * declared position unapplied with nothing to show for it.
     *
     * No alias can arrive here. findTaggedServiceIds() walks getDefinitions() alone, and
     * Alias has no addTag() at all, so an alias cannot carry this tag in the first place.
     */
    private function decoratedServiceOf(ContainerBuilder $container, string $serviceId): string
    {
        $decoration = $container->getDefinition($serviceId)->getDecoratedService();

        if ($decoration === null) {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag but decorates nothing. The tag orders a '
                . 'decorator against its siblings, so it means nothing without `decorates`.',
                $serviceId,
                self::TAG,
            ));
        }

        return $decoration[0];
    }

    /**
     * @param array<mixed, mixed> $tag
     */
    private function declarationOf(string $serviceId, array $tag): OrderedDecorator
    {
        // `decorator` rather than `name`, which Symfony's YAML loader consumes as the tag's own
        // name before this pass ever sees the attributes.
        $name = $tag['decorator'] ?? null;

        if (!\is_string($name) || $name === '') {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag without a "decorator" attribute. That is '
                . 'the stable name others order themselves against, and it is deliberately not '
                . 'the service id — an id may be re-pointed, while the name is the contract.',
                $serviceId,
                self::TAG,
            ));
        }

        return new OrderedDecorator(
            $serviceId,
            $name,
            $this->namesIn($serviceId, $tag, 'after'),
            $this->namesIn($serviceId, $tag, 'before'),
        );
    }

    /**
     * @param array<mixed, mixed> $tag
     *
     * @return list<string>
     */
    private function namesIn(string $serviceId, array $tag, string $attribute): array
    {
        $declared = $tag[$attribute] ?? [];

        // One name is written unwrapped, as it reads better and is the common case.
        if (\is_string($declared)) {
            $declared = [$declared];
        }

        if (!\is_array($declared)) {
            throw new \LogicException(\sprintf(
                'The service "%s" declares "%s" on its "%s" tag as %s. It has to be a name or a '
                . 'list of names.',
                $serviceId,
                $attribute,
                self::TAG,
                \get_debug_type($declared),
            ));
        }

        $names = [];

        foreach ($declared as $name) {
            if (!\is_string($name) || $name === '') {
                throw new \LogicException(\sprintf(
                    'The service "%s" declares a non-name (%s) in "%s" on its "%s" tag.',
                    $serviceId,
                    \get_debug_type($name),
                    $attribute,
                    self::TAG,
                ));
            }

            $names[] = $name;
        }

        return $names;
    }
}
