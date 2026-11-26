<?php

declare(strict_types=1);

namespace Ajajaj\Worker\Exceptions;

/**
 * A rule under `ajajaj_state_guard` that contradicts another or names nothing. It stops the
 * build, because a rule that quietly did nothing could leave code unchecked.
 */
class StateGuardRuleInvalid extends \LogicException {}
