<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Tests\WorkerModeWebTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * `cache_headers.etag` defaults to `true` in the bundle, so the header arrived with the recipe
 * and one key turns it back on. This test is what makes the absence read as deliberate.
 */
final class NoEtagIsPublishedTest extends WorkerModeWebTestCase
{
    #[Test]
    public function a_catalogue_listing_carries_no_etag(): void
    {
        $client = self::createClient();
        $client->request('GET', '/products', parameters: ['limit' => 1]);

        $response = $client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->headers->has('ETag'), 'The catalogue must publish no validator while nothing honours one.');
    }

    /**
     * Pins the missing consumer, which is *why* the header is off rather than merely that it is.
     * Symfony calls `isNotModified()` only from `CacheAttributeListener`, which fires for a
     * controller carrying `#[Cache]`; adding one is what a validator would need to become
     * honest, so this fails at exactly the moment publishing an ETag stops being a lie.
     */
    #[Test]
    public function nothing_answers_a_conditional_request(): void
    {
        $controllersAskingSymfonyToCompareValidators = [];

        foreach ($this->phpFilesIn(__DIR__ . '/../../src') as $file) {
            if (str_contains((string) file_get_contents($file), '#[Cache')) {
                $controllersAskingSymfonyToCompareValidators[] = $file;
            }
        }

        self::assertSame(
            [],
            $controllersAskingSymfonyToCompareValidators,
            'Something now honours a conditional request, so publishing an ETag is worth reconsidering.',
        );
    }

    /**
     * @return iterable<string>
     */
    private function phpFilesIn(string $directory): iterable
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));

        foreach ($files as $file) {
            assert($file instanceof \SplFileInfo);

            if ($file->isFile() && $file->getExtension() === 'php') {
                yield $file->getPathname();
            }
        }
    }
}
