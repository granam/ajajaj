<?php

declare(strict_types=1);

namespace Ajajaj\Api\VersionSupport;

use Ajajaj\Api\ApiVersion;
use Ajajaj\Api\VersionSupport\Exceptions\OperationVersionsDisagree;

/**
 * The intersection of every module's declarations, per operation.
 *
 * Intersection, not union: a union would let one participant promise a version another cannot
 * render, and the response would then name a version its body is not in.
 */
readonly class DeclaredApiVersionSupport implements ApiVersionSupport
{
    /** @var array<string, list<ApiVersion>> */
    private array $byOperation;

    /** @var list<ApiVersion> */
    private array $common;

    /**
     * @param iterable<DeclaresApiVersions> $declarations
     *
     * @throws OperationVersionsDisagree when an operation's declarations leave it unable to produce the default version
     */
    public function __construct(iterable $declarations = [])
    {
        /** @var array<string, list<array{class-string, list<ApiVersion>}>> $participants */
        $participants = [];

        foreach ($declarations as $declaration) {
            foreach ($declaration->producibleVersions() as $producible) {
                $participants[$producible->operation][] = [$declaration::class, $producible->versions];
            }
        }

        $byOperation = [];

        foreach ($participants as $operation => $declared) {
            $versions = ApiVersion::cases();

            foreach ($declared as [, $declaredVersions]) {
                $versions = self::intersect($versions, $declaredVersions);
            }

            if (!\in_array(ApiVersion::default(), $versions, true)) {
                throw new OperationVersionsDisagree((string) $operation, $declared, $versions);
            }

            $byOperation[(string) $operation] = $versions;
        }

        $common = ApiVersion::cases();

        foreach ($byOperation as $versions) {
            $common = self::intersect($common, $versions);
        }

        $this->byOperation = $byOperation;
        $this->common = $common;
    }

    public function versionsFor(string $operation): array
    {
        return $this->byOperation[$operation] ?? ApiVersion::cases();
    }

    public function commonVersions(): array
    {
        return $this->common;
    }

    /**
     * @param list<ApiVersion> $versions
     * @param list<ApiVersion> $allowed
     *
     * @return list<ApiVersion>
     */
    private static function intersect(array $versions, array $allowed): array
    {
        return \array_values(\array_filter(
            $versions,
            static fn(ApiVersion $version): bool => \in_array($version, $allowed, true),
        ));
    }
}
