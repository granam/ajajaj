<?php

declare(strict_types=1);

namespace Ajajaj\Api;

/**
 * The API versions this core speaks.
 *
 * There is no /api prefix and no version segment in any path: the whole application
 * is the API, so a prefix would be noise on every route. Clients pick a version with
 * an Accept header instead, which keeps resource URLs stable across versions —
 * /products stays /products when v2 arrives.
 */
enum ApiVersion: string
{
    case V1 = '1';

    public const string VENDOR = 'ajajaj';

    public static function default(): self
    {
        return self::V1;
    }

    /**
     * The media type a client sends to request this version, e.g.
     * application/vnd.ajajaj.v1+json
     */
    public function mediaType(): string
    {
        return \sprintf('application/vnd.%s.v%s+json', self::VENDOR, $this->value);
    }
}
