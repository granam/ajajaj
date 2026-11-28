<?php

declare(strict_types=1);

namespace Ajajaj\MariaDbPort\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Symfony\Bridge\Doctrine\Types\AbstractUidType;
use Symfony\Component\Uid\Uuid;

/**
 * MariaDB's native `UUID` column (10.7 and later), not Doctrine's `BINARY(16)`, because the
 * core binds ids as strings. On `BINARY(16)` its projection writer fails and its viewer
 * resolver silently finds no roles: see the core's docs/mariadb-port-run.md.
 */
class NativeUuidType extends AbstractUidType
{
    public function getName(): string
    {
        return 'uuid';
    }

    protected function getUidClass(): string
    {
        return Uuid::class;
    }

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'UUID';
    }

    public function convertToDatabaseValue($value, AbstractPlatform $platform): ?string
    {
        return $this->convertToPHPValue($value === '' ? null : $value, $platform)?->toRfc4122();
    }
}
