<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A locale the shop serves, and optionally the locale it falls back to.
 *
 * The parent chain is what makes `sk` usable without translating the catalogue twice:
 * Slovak falls back to Czech, `de-AT` to `de-DE`. Copied from Shopware, whose schema
 * comment describes exactly this — "Child languages inheriting from this parent language".
 *
 * Resolution is deliberately **two hops, not a recursive walk**: requested → parent →
 * default. Shopware does the same, and it keeps the cost fixed and the behaviour
 * predictable. A grandparent is never consulted.
 */
#[ORM\Entity]
#[ORM\Table(name: 'locale')]
class Locale
{
    #[ORM\Id]
    #[ORM\Column(length: 12)]
    private string $code;

    /**
     * Where this locale looks when it has no translation of its own. Null means it falls
     * back only to the shop default — or is the default itself.
     */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'parent_code', referencedColumnName: 'code', nullable: true, onDelete: 'SET NULL')]
    private ?self $parent = null;

    /**
     * Exactly one locale is the shop's default: the last resort when neither the
     * requested locale nor its parent has a translation.
     */
    // Named is_default, not default: the latter is a reserved SQL word, and while
    // Doctrine quotes it in its own DDL, tools that build SQL themselves (the fixtures
    // purger, hand-written diagnostics) do not.
    #[ORM\Column(name: 'is_default')]
    private bool $default = false;

    public function __construct(string $code, ?self $parent = null, bool $default = false)
    {
        $this->code = $code;
        $this->parent = $parent;
        $this->default = $default;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    public function isDefault(): bool
    {
        return $this->default;
    }
}
