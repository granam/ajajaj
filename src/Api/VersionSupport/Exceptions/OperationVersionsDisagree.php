<?php

declare(strict_types=1);

namespace Ajajaj\Api\VersionSupport\Exceptions;

use Ajajaj\Api\ApiVersion;

/**
 * The modules taking part in one operation leave it unable to produce the default version.
 *
 * A wiring mistake no request causes, so it fails the container build rather than answering a
 * client; every participant is named, because the fix is in one of their declarations.
 */
class OperationVersionsDisagree extends \LogicException
{
    /**
     * @param list<array{class-string, list<ApiVersion>}> $participants
     * @param list<ApiVersion> $common
     */
    public function __construct(
        public readonly string $operation,
        public readonly array $participants,
        public readonly array $common,
    ) {
        $declarations = \array_map(
            static fn(array $participant): string => \sprintf('%s declares %s', $participant[0], self::spell($participant[1])),
            $participants,
        );

        parent::__construct(\sprintf(
            'The operation "%s" can only produce versions every module taking part in it declares, '
            . 'and those must include the default, v%s. %s; so it can produce %s. Change one of '
            . 'these declarations, or move the default first if a version is being retired.',
            $operation,
            ApiVersion::default()->value,
            \implode('; ', $declarations),
            $common === [] ? 'no version at all' : 'only ' . self::spell($common),
        ));
    }

    /**
     * @param list<ApiVersion> $versions
     */
    private static function spell(array $versions): string
    {
        if ($versions === []) {
            return 'no version';
        }

        return \implode(', ', \array_map(static fn(ApiVersion $version): string => 'v' . $version->value, $versions));
    }
}
