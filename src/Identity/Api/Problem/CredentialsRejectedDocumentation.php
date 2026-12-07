<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Api\Problem;

use Ajajaj\Api\Problem\DocumentsProblemType;
use Ajajaj\Identity\Api\Exceptions\CredentialsRejected;

readonly class CredentialsRejectedDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return CredentialsRejected::class;
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'A token request was refused: the e-mail and password do not match an active '
            . 'account, or the refresh token is unknown, expired or already used. Which of these '
            . 'is never said. A refresh token used twice also revokes every refresh token issued '
            . 'from the same login, so log in again with the password.';
    }
}
