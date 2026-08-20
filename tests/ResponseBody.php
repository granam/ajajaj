<?php

declare(strict_types=1);

namespace Ajajaj\Tests;

use Symfony\Component\HttpFoundation\Response;

/**
 * Reads a response body as a string or as decoded JSON.
 *
 * `Response::getContent()` is declared `string|false` — false is what a streamed response
 * returns, which this API never sends. Every test that decodes a body would otherwise
 * either narrow that itself or hand `false` to `json_decode()`, so the narrowing lives
 * here once and says why it holds.
 */
final class ResponseBody
{
    public static function of(Response $response): string
    {
        $content = $response->getContent();

        if ($content === false) {
            throw new \LogicException('The response is streamed and has no body to read.');
        }

        return $content;
    }

    /**
     * @return array<string, mixed>
     */
    public static function json(Response $response): array
    {
        $decoded = \json_decode(self::of($response), true, flags: \JSON_THROW_ON_ERROR);

        if (!\is_array($decoded)) {
            throw new \LogicException(\sprintf(
                'Expected a JSON object body, got %s.',
                \get_debug_type($decoded),
            ));
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
