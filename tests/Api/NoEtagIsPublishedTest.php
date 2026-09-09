<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * `cache_headers.etag` defaults to `true` in the bundle, so the header arrived with the recipe
 * and one key turns it back on. This test is what makes the absence read as deliberate.
 *
 * The measurement behind the decision is in `docs/etag-and-conditional-requests.md`: compute
 * dominates transfer at every page size served, so a validator derived from the rendered answer
 * can only ever save bytes, and every cheaper one needs schema this project does not have.
 */
final class NoEtagIsPublishedTest extends WorkerModeWebTestCase
{
    /**
     * The detail endpoint needs a product to answer about, and the test database is reset from
     * the migration history rather than loaded with fixtures — so the development catalogue's
     * codes do not exist here.
     */
    private const string PRODUCT_CODE = '1560';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $entityManager->persist(new Locale('cs', default: true));

        $product = new Product(self::PRODUCT_CODE, new Money(47000, 'CZK'), FixedClock::instant());
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Popis.');
        $entityManager->persist($product);

        $entityManager->flush();
    }

    #[Test]
    public function a_catalogue_listing_carries_no_etag(): void
    {
        $this->client->request('GET', '/products', parameters: ['limit' => 1]);

        $response = $this->client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->headers->has('ETag'), 'The catalogue must publish no validator while nothing honours one.');
    }

    /**
     * `cache_headers` is global to API Platform's operations, so re-enabling the key puts the
     * header back on the item operation as well — which a test naming only the listing would
     * not see. `/health` is here for the opposite reason: it is a plain controller that
     * `cache_headers` cannot reach at all, so it fails only if a validator ever arrives from
     * somewhere else, such as a response listener added later.
     *
     * @param array<string, string|int> $parameters
     */
    #[Test]
    #[TestWith(['/products', ['limit' => 1]])]
    #[TestWith(['/products/' . self::PRODUCT_CODE, []])]
    #[TestWith(['/health', []])]
    public function no_endpoint_publishes_a_validator(string $path, array $parameters): void
    {
        $this->client->request('GET', $path, parameters: $parameters);

        $response = $this->client->getResponse();

        self::assertSame(
            200,
            $response->getStatusCode(),
            \sprintf('%s must answer before it can be asked about its validator.', $path),
        );
        self::assertFalse(
            $response->headers->has('ETag'),
            \sprintf('%s publishes a validator, and nothing honours one.', $path),
        );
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
