<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Api;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\Identity\AuthenticatedClient;
use Ajajaj\Tests\PublishedSpecification;
use Ajajaj\Tests\PutOfferingWebTestCase;
use Ajajaj\Tests\ResponseBody;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * PUT on a deployment that turned it on: the body is the whole product, so what it leaves out
 * is gone afterwards, exactly as if the product had been created from that body at this code.
 */
class ProductReplaceEndpointTest extends PutOfferingWebTestCase
{
    private KernelBrowser $client;

    /** @var array<string, string> */
    private array $credential;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->credential = AuthenticatedClient::writingProducts($this->client);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $entityManager->persist(new Locale('pl'));
        $entityManager->persist(new Locale('cs', default: true));

        $existing = new Product('1560', new Money(47000, 'EUR'), FixedClock::instant());
        $existing->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Původní popis.');
        $existing->translate('pl', 'Krem kolagenowy', 'krem-kolagenowy', 'Opis.');
        $existing->getDefaultVariant()->setAvailable(false);
        $entityManager->persist($existing);

        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    public function what_the_body_leaves_out_is_gone_afterwards(): void
    {
        $replaced = $this->put('1560', [
            'price' => 52000,
            'translations' => ['cs' => ['name' => 'Sérum', 'slug' => 'serum']],
        ]);

        $product = $this->stored('1560');

        // Each of these would have survived a PATCH with the same body. Asserted before the
        // status, which a product left in EUR would turn into a 406 and hide which one failed.
        self::assertNull($product->getTranslation('cs')?->getDescription());
        self::assertNull($product->getTranslation('pl'), 'A locale left out of the body is removed.');
        self::assertSame('CZK', $product->getDefaultVariant()->getPrice()->currency, 'currency falls back to the shop default, as on a create');
        self::assertTrue($product->getDefaultVariant()->isAvailable(), 'available falls back to what a created product gets');

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), \json_encode($replaced, \JSON_THROW_ON_ERROR));
        self::assertSame(52000, $product->getDefaultVariant()->getPrice()->amount);
        self::assertSame('Sérum', $product->getTranslation('cs')?->getName());
        self::assertSame('1560', $replaced['code']);
        self::assertSame('Sérum', $replaced['name']);
        self::assertArrayNotHasKey('description', \array_filter($replaced, static fn(mixed $value): bool => $value !== null));
    }

    #[Test]
    public function every_member_sent_is_stored(): void
    {
        $this->put('1560', [
            'code' => '1560',
            'price' => 1000,
            'currency' => 'CZK',
            'available' => false,
            'translations' => [
                'cs' => ['name' => 'Sérum', 'slug' => 'serum', 'description' => 'Nový popis.'],
                'pl' => ['name' => 'Serum', 'slug' => 'serum-pl'],
            ],
        ]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $product = $this->stored('1560');

        self::assertSame(1000, $product->getDefaultVariant()->getPrice()->amount);
        self::assertSame('CZK', $product->getDefaultVariant()->getPrice()->currency);
        self::assertFalse($product->getDefaultVariant()->isAvailable());
        self::assertSame('Nový popis.', $product->getTranslation('cs')?->getDescription());
        $polish = $product->getTranslation('pl');
        self::assertNotNull($polish);
        self::assertSame('serum-pl', $polish->getSlug());
        self::assertNull($polish->getDescription());
    }

    #[Test]
    public function a_differing_code_is_refused_and_nothing_changes(): void
    {
        $this->put('1560', self::wholeProduct(['code' => '9999']));

        $body = ResponseBody::json($this->client->getResponse());

        // Replacement reads the body as the resource, so a code in it could be taken as a
        // request to move the product; it is the address, and moving it is refused as on PATCH.
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/code', self::pointerOf($body));
        $this->assertUnchanged();
    }

    #[Test]
    public function a_missing_price_is_refused_rather_than_written_as_nothing(): void
    {
        $body = self::wholeProduct();
        unset($body['price']);

        $this->put('1560', $body);

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/price', self::pointerOf($problem));
        $this->assertUnchanged();
    }

    /**
     * Without the shop's own locale no GET could render the product, and the listing renders
     * every product, so one such row would 500 the whole collection.
     */
    #[Test]
    public function the_shop_locale_cannot_be_left_out(): void
    {
        $this->put('1560', self::wholeProduct([
            'translations' => ['pl' => ['name' => 'Serum', 'slug' => 'serum-pl']],
        ]));

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/translations', self::pointerOf($problem));
        $this->assertUnchanged();

        // In EUR, the stored product's currency: the listing renders every product.
        $this->client->request('GET', '/products?currency=EUR');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function a_translation_without_a_name_is_refused(): void
    {
        $this->put('1560', self::wholeProduct(['translations' => ['cs' => ['slug' => 'serum']]]));

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/translations/cs/name', self::pointerOf($problem));
        $this->assertUnchanged();
    }

    /**
     * In a whole product a locale is listed or left out; `null` is merge-patch's spelling of a
     * removal, and a client sending it believes it is patching.
     */
    #[Test]
    public function a_locale_sent_as_null_is_refused(): void
    {
        $this->put('1560', self::wholeProduct([
            'translations' => ['cs' => ['name' => 'Sérum', 'slug' => 'serum'], 'pl' => null],
        ]));

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/translations/pl', self::pointerOf($problem));
        $this->assertUnchanged();
    }

    /**
     * The entity's own constraints refuse only after replace() has rewritten the managed
     * product in memory, so this is the refusal that could leak a half-written one.
     */
    #[Test]
    public function a_refusal_by_the_entity_constraints_changes_nothing(): void
    {
        $this->put('1560', self::wholeProduct([
            'translations' => ['cs' => ['name' => 'Sérum', 'slug' => 'Not A Slug']],
        ]));

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/translations/cs/slug', self::pointerOf($problem));
        $this->assertUnchanged();
    }

    #[Test]
    public function the_vendor_media_type_is_accepted(): void
    {
        $this->put('1560', self::wholeProduct(), 'application/vnd.ajajaj.v1+json');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(52000, $this->stored('1560')->getDefaultVariant()->getPrice()->amount);
    }

    #[Test]
    public function an_unknown_member_is_refused(): void
    {
        $this->put('1560', self::wholeProduct(['desciption' => 'typo']));

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $this->assertUnchanged();
    }

    #[Test]
    public function a_product_that_does_not_exist_is_not_created(): void
    {
        $this->put('7777', self::wholeProduct());

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertNull(
            self::getContainer()->get(EntityManagerInterface::class)
                ->getRepository(Product::class)->findOneBy(['code' => '7777']),
        );
    }

    /**
     * The media type is what tells the two verbs apart: a merge patch sent to PUT would clear
     * every member its sender meant to leave alone.
     */
    #[Test]
    public function a_merge_patch_body_is_refused(): void
    {
        $this->put('1560', self::wholeProduct(), 'application/merge-patch+json');

        self::assertSame(415, $this->client->getResponse()->getStatusCode());
        $this->assertUnchanged();
    }

    #[Test]
    public function replacing_needs_the_write_permission(): void
    {
        $this->client->request(
            'PUT',
            '/products/1560',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: \json_encode(self::wholeProduct(), \JSON_THROW_ON_ERROR),
        );

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/authentication-required', ResponseBody::json($this->client->getResponse())['type'] ?? null);
        $this->assertUnchanged();
    }

    /**
     * Refused before the body is read: an anonymous caller learns nothing about what a valid
     * replacement would look like.
     */
    #[Test]
    public function an_invalid_body_is_refused_for_being_unauthenticated_rather_than_invalid(): void
    {
        $this->client->request(
            'PUT',
            '/products/1560',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: '{}',
        );

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        $this->assertUnchanged();
    }

    #[Test]
    public function an_account_without_the_write_permission_is_refused_and_told_which_one(): void
    {
        $this->credential = AuthenticatedClient::holding($this->client, ['catalogue.product:read'], 'reader@example.test');
        $this->put('1560', self::wholeProduct());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/permission-denied', $problem['type'] ?? null);
        self::assertIsArray($problem['metadata'] ?? null);
        self::assertIsArray($problem['metadata']['expected'] ?? null);
        self::assertSame('catalogue.product:write', $problem['metadata']['expected']['permission'] ?? null);
        $this->assertUnchanged();
    }

    #[Test]
    public function a_replaced_product_and_a_refusal_match_the_published_schema(): void
    {
        $this->put('1560', self::wholeProduct());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        PublishedSpecification::assertResponseMatches($this, $this->client, 'put', '/products/1560', $this->client->getResponse());

        $this->put('1560', self::wholeProduct(['code' => '9999', 'price' => -1]));
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        PublishedSpecification::assertResponseMatches($this, $this->client, 'put', '/products/1560', $this->client->getResponse());
    }

    #[Test]
    public function put_is_documented_as_replacement(): void
    {
        $this->client->request('GET', '/openapi.json');
        $specification = ResponseBody::json($this->client->getResponse());

        self::assertIsArray($specification['paths']);
        self::assertIsArray($specification['paths']['/products/{code}']);
        $operation = $specification['paths']['/products/{code}']['put'] ?? null;

        self::assertIsArray($operation, 'A deployment that offers PUT documents it.');
        self::assertIsString($operation['description']);
        self::assertStringContainsString('replace', \strtolower($operation['description']));

        // The machine-readable half: a generated client must send what replacement cannot
        // do without, which the PATCH schema can never require.
        self::assertIsArray($operation['requestBody']);
        self::assertIsArray($operation['requestBody']['content']);
        self::assertIsArray($operation['requestBody']['content']['application/json']);
        $schema = $operation['requestBody']['content']['application/json']['schema'] ?? null;
        self::assertIsArray($schema);
        self::assertSame(['price', 'translations'], $schema['required'] ?? null);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function put(string $code, array $body, string $contentType = 'application/json'): array
    {
        $this->client->request(
            'PUT',
            '/products/' . $code,
            server: ['CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json'] + $this->credential,
            content: \json_encode($body, \JSON_THROW_ON_ERROR),
        );

        $content = ResponseBody::of($this->client->getResponse());

        return $content === '' ? [] : ResponseBody::json($this->client->getResponse());
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private static function wholeProduct(array $override = []): array
    {
        return $override + [
            'price' => 52000,
            'translations' => [
                'cs' => ['name' => 'Sérum', 'slug' => 'serum', 'description' => 'Nový popis.'],
                'pl' => ['name' => 'Serum', 'slug' => 'serum-pl'],
            ],
        ];
    }

    private function stored(string $code): Product
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $product = $entityManager->getRepository(Product::class)->findOneBy(['code' => $code]);
        self::assertNotNull($product);

        return $product;
    }

    private function assertUnchanged(): void
    {
        $product = $this->stored('1560');

        self::assertSame(47000, $product->getDefaultVariant()->getPrice()->amount);
        self::assertSame('EUR', $product->getDefaultVariant()->getPrice()->currency);
        self::assertFalse($product->getDefaultVariant()->isAvailable());
        self::assertSame('Původní popis.', $product->getTranslation('cs')?->getDescription());
        self::assertSame('Opis.', $product->getTranslation('pl')?->getDescription());
    }

    /**
     * @param array<string, mixed> $problem
     */
    private static function pointerOf(array $problem): string
    {
        self::assertIsArray($problem['metadata'] ?? null);
        self::assertIsArray($problem['metadata']['given'] ?? null);
        self::assertIsString($problem['metadata']['given']['pointer'] ?? null);

        return $problem['metadata']['given']['pointer'];
    }
}
