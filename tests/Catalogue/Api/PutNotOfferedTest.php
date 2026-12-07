<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Api;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\Identity\AuthenticatedClient;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The shipped default: PUT is absent rather than refused, so the route and the documentation
 * agree that it does not exist. A route left live behind missing documentation would be a
 * destructive verb nobody opted into.
 */
class PutNotOfferedTest extends WorkerModeWebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Locale('cs', default: true));

        $existing = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $existing->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Původní popis.');
        $entityManager->persist($existing);

        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    public function put_answers_405_naming_the_verbs_that_exist_and_changes_nothing(): void
    {
        $credential = AuthenticatedClient::writingProducts($this->client);

        $this->client->request(
            'PUT',
            '/products/1560',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'] + $credential,
            content: \json_encode([
                'price' => 1,
                'translations' => ['cs' => ['name' => 'Jiný', 'slug' => 'jiny']],
            ], \JSON_THROW_ON_ERROR),
        );

        $response = $this->client->getResponse();

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET, PATCH', $response->headers->get('Allow'));
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame('/errors/method-not-allowed', ResponseBody::json($response)['type'] ?? null);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $product = $entityManager->getRepository(Product::class)->findOneBy(['code' => '1560']);

        self::assertNotNull($product);
        self::assertSame(47000, $product->getDefaultVariant()->getPrice()->amount);
        self::assertSame('Původní popis.', $product->getTranslation('cs')?->getDescription());
    }

    #[Test]
    public function the_documentation_does_not_mention_put(): void
    {
        $this->client->request('GET', '/openapi.json');
        $specification = ResponseBody::json($this->client->getResponse());

        self::assertIsArray($specification['paths']);

        foreach ($specification['paths'] as $path => $operations) {
            self::assertIsArray($operations);
            self::assertArrayNotHasKey('put', $operations, (string) $path);
        }

        // Not even in prose: a deployment without PUT reads as one where it was never built.
        // Matched on decoded strings, where an escaped newline cannot hide a word boundary.
        foreach (self::stringsIn($specification) as $string) {
            self::assertStringNotContainsString('ProductPut', $string);
            self::assertDoesNotMatchRegularExpression('/\\bPUT\\b/', $string);
        }
    }

    /**
     * @param array<mixed> $value
     *
     * @return iterable<string>
     */
    private static function stringsIn(array $value): iterable
    {
        foreach ($value as $key => $member) {
            yield (string) $key;

            if (\is_array($member)) {
                yield from self::stringsIn($member);
            } elseif (\is_string($member)) {
                yield $member;
            }
        }
    }

    #[Test]
    public function a_read_does_not_list_put_among_the_allowed_methods(): void
    {
        $this->client->request('GET', '/products/1560', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('OPTIONS, HEAD, GET, PATCH', $this->client->getResponse()->headers->get('Allow'));
    }
}
