<?php

declare(strict_types=1);

namespace Ajajaj\Ordering;

/**
 * What a constraint naming something absent means, which differs by mechanism rather than
 * being one right answer.
 *
 * docs/listener-ordering.md asks for Refuse, and gives the reason: a silently ignored typo
 * degrades to arbitrary order with no error, which is Vendure's second bug. Pipeline hooks
 * nevertheless Ignore, because there the absent name is the documented case — a hook ordered
 * against a plugin that is not installed is a normal configuration, and the constraint has
 * nothing left to constrain.
 *
 * Decorators have no such case: every decorator of one service is compiled into one
 * container, so a name that is not there is a name that is wrong.
 *
 * Stated per caller rather than defaulted, so neither mechanism inherits the other's answer
 * by accident — the two are opposite and both are deliberate.
 */
enum UnknownTargetPolicy
{
    case Ignore;
    case Refuse;
}
