<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Token\Exceptions;

/**
 * Reaches a client only as `credentials-rejected`, whatever the reason, so a stolen token's
 * holder cannot learn whether it was spent, expired or never existed.
 */
class RefreshTokenRejected extends \RuntimeException {}
