<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Token\Exceptions;

/**
 * Never reaches a client as itself: the authenticator answers `authentication-required`, so a
 * forged token and an expired one cannot be told apart from outside.
 */
class AccessTokenRejected extends \RuntimeException {}
