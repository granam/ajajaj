<?php

declare(strict_types=1);

namespace Ajajaj\Worker\Exceptions;

/**
 * Thrown while the container compiles, so a stateful service fails the build.
 */
class ServiceKeepsUnsafeState extends \LogicException {}
