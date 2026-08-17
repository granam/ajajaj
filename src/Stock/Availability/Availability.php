<?php

declare(strict_types=1);

namespace Ajajaj\Stock\Availability;

/**
 * Whether a variant can be sold right now.
 *
 * An enum rather than a boolean, because "in stock" is a decision and not an attribute
 * (docs/core-code-study.md): a shop that sells on backorder, one that pre-sells an unreleased
 * product, and one that has simply run out are three different answers a storefront renders
 * differently, and a boolean can only carry two.
 *
 * P0 uses two of these cases. The others exist in the contract from the start so a caller is
 * written against the real shape — a `match` over this enum is exhaustive and a new case
 * makes every consumer fail to compile rather than silently fall through to "unavailable".
 * That is the same reason PriceContext carries a customer group it does not yet use.
 */
enum Availability: string
{
    case InStock = 'in_stock';

    case OutOfStock = 'out_of_stock';

    /**
     * Sellable, but not held. Distinct from InStock because a storefront must be able to say
     * so — a customer who is told "in stock" and then waits three weeks does not come back.
     */
    case OnBackorder = 'on_backorder';

    /**
     * Not sellable yet, and deliberately so. Distinct from OutOfStock because the remedy
     * differs: one is a date, the other is a restock nobody has promised.
     */
    case PreOrder = 'pre_order';

    /**
     * The one question a storefront asks most, given a name so call sites do not each
     * re-derive it — and each get it subtly differently once backorder arrives.
     */
    public function isSellable(): bool
    {
        return match ($this) {
            self::InStock, self::OnBackorder, self::PreOrder => true,
            self::OutOfStock => false,
        };
    }
}
