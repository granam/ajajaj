<?php

declare(strict_types=1);

namespace Ajajaj\Worker;

/**
 * Thrown while the container compiles, so a stateful service fails the build.
 */
final class StatefulResidentService extends \LogicException {}
