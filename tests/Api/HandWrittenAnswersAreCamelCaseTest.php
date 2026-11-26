<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The entrypoint and `/health` are written by hand, so nothing but a test keeps their member
 * names camelCase.
 */
class HandWrittenAnswersAreCamelCaseTest extends WorkerModeWebTestCase
{
    #[Test]
    public function the_entrypoint_names_its_members_in_camel_case(): void
    {
        self::assertSame(
            ['api', 'version', 'mediaType', 'supportedVersions', 'resources'],
            \array_keys($this->answerTo('/')),
        );
    }

    #[Test]
    public function health_names_its_members_in_camel_case(): void
    {
        $health = $this->answerTo('/health');

        self::assertSame(
            ['status', 'application', 'environment', 'php', 'symfony', 'workerMode', 'opcache', 'directories'],
            \array_keys($health),
        );
        self::assertIsArray($health['opcache']);
        self::assertSame(['validateTimestamps', 'preloadedScripts'], \array_keys($health['opcache']));
        self::assertIsArray($health['directories']);
        self::assertSame(['buildDir', 'cacheDir', 'split'], \array_keys($health['directories']));
    }

    /** @return array<string, mixed> */
    private function answerTo(string $path): array
    {
        $client = self::createClient();
        $client->request('GET', $path);

        self::assertSame(200, $client->getResponse()->getStatusCode());

        return ResponseBody::json($client->getResponse());
    }
}
