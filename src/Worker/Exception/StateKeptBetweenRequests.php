<?php

declare(strict_types=1);

namespace Ajajaj\Worker\Exception;

/**
 * Thrown while the container compiles, so a stateful service fails the build.
 */
class StateKeptBetweenRequests extends \LogicException {}
