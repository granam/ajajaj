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
 * The write contract from docs/write-api.md, exercised end to end.
 *
 * Two properties carry the whole design and are the reason most of these tests exist: a
 * request wrong in several fields reports all of them at once, and `absent` ≠ `explicit
 * clear` survives the round trip. Both fail silently if broken — the first returns a
 * perfectly valid single-error body, the second a 200 having quietly emptied a column — so
 * neither is visible without a test that looks for it specifically.
 */
class ProductWriteEndpointTest extends WorkerModeWebTestCase
{
    private const string MERGE_PATCH = 'application/merge-patch+json';

    private KernelBrowser $client;

    /**
     * The write endpoints require catalogue.product:write, so every request here carries a
     * credential holding it. What happens *without* one is not this class's subject — it is
     * WriteEndpointsRequirePermissionTest's, which asserts the refusals directly rather than
     * leaving them as an incidental property of tests about merge-patch semantics.
     *
     * @var array<string, string>
     */
    private array $credential;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->credential = AuthenticatedClient::writingProducts($this->client);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        // Polish first, so a negotiation that answers an unmatched header with "the first
        // served locale" cannot pass here by coincidence — findAll() imposes no order.
        $entityManager->persist(new Locale('pl'));
        $entityManager->persist(new Locale('cs', default: true));

        $existing = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $existing->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Původní popis.');
        $entityManager->persist($existing);

        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    public function a_product_is_created_from_a_body_and_answers_as_a_read_would(): void
    {
        $created = $this->post([
            'code' => '2001',
            'price' => 52000,
            'currency' => 'CZK',
            'translations' => ['cs' => ['name' => 'Sérum', 'slug' => 'serum']],
        ]);

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
        self::assertSame('2001', $created['code']);
        self::assertSame(52000, $created['price']);
        self::assertSame('CZK', $created['currency']);
        self::assertSame('Sérum', $created['name']);

        // The same shape a later GET returns, because both go through one presenter. A
        // hand-built write response would be a second definition of a product and would
        // drift from this one field by field.
        self::assertSame($created, $this->get('/products/2001'));
    }

    #[Test]
    public function a_code_is_generated_when_the_body_names_none(): void
    {
        $created = $this->post([
            'price' => 30000,
            'translations' => ['cs' => ['name' => 'Bez kódu', 'slug' => 'bez-kodu']],
        ]);

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
        self::assertNotSame('', $created['code']);
        // Drawn from the catalogue sequence, which zero-pads. Asserting the shape rather
        // than a value keeps the test from pinning the sequence's current position.
        self::assertIsString($created['code']);
        self::assertMatchesRegularExpression('/^\d+$/', $created['code']);
    }

    /**
     * The distinction the whole contract exists for, and the one a nullable DTO cannot make.
     */
    #[Test]
    public function an_omitted_member_is_preserved_while_null_clears_it(): void
    {
        $unchanged = $this->patch('1560', ['price' => 51000]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(51000, $unchanged['price']);
        // Never mentioned, so never touched. This is the assertion that fails the moment the
        // body is deserialized into a DTO with a nullable property.
        self::assertSame('Původní popis.', $unchanged['description']);

        $cleared = $this->patch('1560', ['translations' => ['cs' => ['description' => null]]]);

        self::assertNull($cleared['description']);
        // And the price the previous patch set is still there: clearing one member does not
        // reset the others.
        self::assertSame(51000, $cleared['price']);
    }

    #[Test]
    public function an_empty_string_is_a_value_and_not_a_clear(): void
    {
        $patched = $this->patch('1560', ['translations' => ['cs' => ['description' => '']]]);

        // The third state. Shoptet's rule reads the other way for a CSV column — where an
        // empty cell clears — because a CSV has no way to spell null; JSON does, so the empty
        // string stays an ordinary value and `null` carries the clear.
        self::assertSame('', $patched['description']);
    }

    #[Test]
    public function every_failing_field_is_reported_in_one_response(): void
    {
        $this->post([
            'code' => 'not a valid code',
            'price' => 12000,
            'translations' => ['cs' => ['name' => '', 'slug' => 'Not A Slug']],
        ]);

        $body = ResponseBody::json($this->client->getResponse());

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/request-has-several-problems', $body['type']);
        self::assertArrayHasKey('errors', $body);

        $pointers = self::pointersOf($body);

        // Three separate rules, three problems, one round trip. Reporting only the first
        // would make a client fix them one at a time — the failure criteriaFrom() was
        // rewritten to stop committing for query parameters.
        self::assertContains('/code', $pointers);
        self::assertContains('/translations/cs/name', $pointers);
        self::assertContains('/translations/cs/slug', $pointers);

        self::assertIsList($body['errors']);

        foreach ($body['errors'] as $problem) {
            self::assertIsArray($problem);
            self::assertSame('/errors/request-field-invalid', $problem['type']);
            self::assertSame(422, $problem['status']);
        }
    }

    /**
     * A create is validated in one pass, not two. It used to throw after reading price,
     * currency and code, and only then read availability and translations — so a body wrong in
     * both halves reported the price, and the client heard about the translation only after
     * fixing the price and retrying. One field per round trip is what this API refuses.
     */
    #[Test]
    public function a_create_reports_failures_from_both_halves_of_the_body_at_once(): void
    {
        $this->post([
            'price' => '47000',
            'translations' => ['cs' => ['name' => 123, 'slug' => 'ok-slug']],
        ]);

        $body = ResponseBody::json($this->client->getResponse());

        self::assertSame(422, $this->client->getResponse()->getStatusCode());

        $pointers = self::pointersOf($body);

        self::assertContains('/price', $pointers);
        self::assertContains('/translations/cs/name', $pointers);
    }

    /**
     * A refused create must not consume a product code. `nextval` is deliberately not rolled
     * back — that is what makes it safe under concurrency — so a client retrying a 422 would
     * otherwise burn a code per attempt and leave permanent gaps in the generated series.
     */
    #[Test]
    public function a_refused_create_does_not_consume_a_generated_code(): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->post(['price' => 1000, 'translations' => ['cs' => ['name' => 'X', 'slug' => 'Bad Slug']]]);

            self::assertSame(422, $this->client->getResponse()->getStatusCode());
        }

        $first = $this->post(['price' => 1000, 'translations' => ['cs' => ['name' => 'A', 'slug' => 'a']]]);
        $second = $this->post(['price' => 1000, 'translations' => ['cs' => ['name' => 'B', 'slug' => 'b']]]);

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
        self::assertIsString($first['code']);
        self::assertIsString($second['code']);

        // Consecutive, so the three refused attempts drew nothing from the sequence.
        self::assertSame(1, (int) $second['code'] - (int) $first['code']);
    }

    #[Test]
    public function a_single_failure_is_not_wrapped_in_an_array(): void
    {
        $this->post([
            'price' => 12000,
            'translations' => ['cs' => ['name' => 'Jméno', 'slug' => 'Not A Slug']],
        ]);

        $body = ResponseBody::json($this->client->getResponse());

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/request-field-invalid', $body['type']);
        // One problem stays one problem. Wrapping it would make every client unwrap a
        // one-element array forever, for what is by far the common case.
        self::assertArrayNotHasKey('errors', $body);
        self::assertSame('/translations/cs/slug', self::pointerOf($body));
        self::assertSame('Not A Slug', self::givenValueOf($body));
    }

    #[Test]
    public function a_body_that_is_not_json_is_refused_as_unreadable_rather_than_invalid(): void
    {
        $this->client->request(
            'POST',
            '/products',
            server: ['CONTENT_TYPE' => 'application/json'] + $this->credential,
            content: '{"price": ',
        );

        $body = ResponseBody::json($this->client->getResponse());

        // 400, not 422: the endpoint could not read the request at all, which is a different
        // remedy from a value that broke a rule.
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/request-body-unreadable', $body['type']);
        self::assertSame('', self::pointerOf($body));
    }

    #[Test]
    public function a_json_array_is_refused_because_a_merge_patch_is_an_object(): void
    {
        $this->client->request(
            'POST',
            '/products',
            server: ['CONTENT_TYPE' => 'application/json'] + $this->credential,
            content: '[{"price": 100}]',
        );

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertSame(
            '/errors/request-body-unreadable',
            ResponseBody::json($this->client->getResponse())['type'],
        );
    }

    #[Test]
    public function an_unknown_member_is_refused_rather_than_ignored(): void
    {
        $this->patch('1560', ['desciption' => 'typo']);

        $body = ResponseBody::json($this->client->getResponse());

        // Accepting it quietly would answer 200 having stored nothing, and the client would
        // believe it saved — the same failure an unknown query parameter is refused for.
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/request-field-invalid', $body['type']);
        self::assertSame('/desciption', self::pointerOf($body));
        // The value the client sent, not null: `given.value` means "what you sent" on every
        // problem type, and a typo'd field is exactly where someone needs to see what reached
        // the server.
        self::assertSame('typo', self::givenValueOf($body));
        self::assertIsString($body['detail']);
        self::assertStringContainsString('desciption', $body['detail']);
    }

    #[Test]
    public function a_value_of_the_wrong_type_is_refused_by_pointer_rather_than_fatal(): void
    {
        $this->patch('1560', ['price' => '51000']);

        $body = ResponseBody::json($this->client->getResponse());

        // A string reaching Money's int parameter is a TypeError, which would be a 500
        // blaming us for a request we should have refused.
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/price', self::pointerOf($body));
        self::assertSame('51000', self::givenValueOf($body));
    }

    #[Test]
    public function the_code_cannot_be_changed_by_a_patch(): void
    {
        $this->patch('1560', ['code' => '9999']);

        $body = ResponseBody::json($this->client->getResponse());

        // Refused, not ignored: a client that asked to rename must not receive a 200 that
        // renamed nothing.
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/code', self::pointerOf($body));
    }

    #[Test]
    public function a_currency_cannot_be_changed_without_a_price(): void
    {
        $this->patch('1560', ['currency' => 'EUR']);

        $body = ResponseBody::json($this->client->getResponse());

        // Alone it would reinterpret 47000 CZK as 47000 EUR — a twenty-fold price change no
        // client can have meant.
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/currency', self::pointerOf($body));
    }

    /**
     * A number too large for a float overflows to INF, which `is_scalar()` calls a scalar — so
     * it was echoed into `given.value` and detonated at serialization: "Inf and NaN cannot be
     * JSON encoded", a 500 while rendering an otherwise perfectly correct 422. It fires from
     * any member, not just a numeric one, because every refusal publishes what the client sent.
     */
    #[Test]
    public function a_number_too_large_to_be_a_float_does_not_break_the_error_body(): void
    {
        foreach (['price', 'available', 'code', 'zzz'] as $member) {
            // Sent as raw text: PHP cannot json_encode INF either, so building this body with
            // json_encode() would fail in the test rather than in the API.
            $this->client->request(
                'PATCH',
                '/products/1560',
                server: ['CONTENT_TYPE' => self::MERGE_PATCH] + $this->credential,
                content: \sprintf('{"%s": 1e400}', $member),
            );

            self::assertSame(422, $this->client->getResponse()->getStatusCode(), $member);

            $body = ResponseBody::json($this->client->getResponse());

            // Named by its type rather than echoed, the same treatment a nested object gets.
            self::assertSame('float', self::givenValueOf($body), $member);
        }
    }

    /**
     * Newly reachable, because until this branch nothing could set a price from a request:
     * `Money` validates its currency and not its amount, deliberately, since a later refund is
     * a signed amount over the same value object. So the sign is checked where the meaning is
     * known — a *price* cannot be negative.
     */
    #[Test]
    public function a_negative_price_is_refused_on_both_paths(): void
    {
        $created = $this->post([
            'code' => 'NEG',
            'price' => -5,
            'translations' => ['cs' => ['name' => 'n', 'slug' => 'neg']],
        ]);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/price', self::pointerOf($created));

        $patched = $this->patch('1560', ['price' => -1]);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/price', self::pointerOf($patched));

        // Zero is allowed: a giveaway is priced at nothing, which is a price.
        $free = $this->patch('1560', ['price' => 0]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(0, $free['price']);
    }

    #[Test]
    public function a_price_is_required_when_creating(): void
    {
        $this->post(['translations' => ['cs' => ['name' => 'Bez ceny', 'slug' => 'bez-ceny']]]);

        $body = ResponseBody::json($this->client->getResponse());

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/price', self::pointerOf($body));
    }

    /**
     * A write answers with the product as a reader would see it, so it negotiates the same
     * way — a regional tag reaches the translation of the language it names rather than
     * falling to the shop default past text that exists.
     */
    #[Test]
    public function a_write_renders_its_answer_in_the_regional_locales_language(): void
    {
        $this->client->request(
            'PATCH',
            '/products/1560',
            server: ['CONTENT_TYPE' => self::MERGE_PATCH, 'HTTP_ACCEPT_LANGUAGE' => 'pl-PL'] + $this->credential,
            content: (string) \json_encode(['translations' => ['pl' => ['name' => 'Krem', 'slug' => 'krem']]]),
        );

        $written = ResponseBody::json($this->client->getResponse());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('Krem', $written['name']);
        self::assertArrayNotHasKey('fallback', $written);
    }

    /**
     * A header naming nothing served is answered in the shop default, which is a decision
     * rather than whichever locale row came back first.
     */
    #[Test]
    public function a_write_naming_an_unserved_language_answers_in_the_shop_default(): void
    {
        $this->client->request(
            'PATCH',
            '/products/1560',
            server: ['CONTENT_TYPE' => self::MERGE_PATCH, 'HTTP_ACCEPT_LANGUAGE' => 'en-GB'] + $this->credential,
            content: (string) \json_encode(['translations' => ['pl' => ['name' => 'Krem', 'slug' => 'krem']]]),
        );

        $written = ResponseBody::json($this->client->getResponse());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('Kolagenový krém', $written['name']);
    }

    #[Test]
    public function one_locale_is_patched_without_disturbing_another(): void
    {
        $this->patch('1560', ['translations' => ['pl' => ['name' => 'Krem', 'slug' => 'krem']]]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $czech = $this->get('/products/1560', ['HTTP_ACCEPT_LANGUAGE' => 'cs']);
        $polish = $this->get('/products/1560', ['HTTP_ACCEPT_LANGUAGE' => 'pl']);

        // Merge-patch one level down: naming `pl` must leave `cs` exactly as it was.
        self::assertSame('Kolagenový krém', $czech['name']);
        self::assertSame('Krem', $polish['name']);
    }

    #[Test]
    public function a_locale_sent_as_null_is_removed(): void
    {
        $this->patch('1560', ['translations' => ['pl' => ['name' => 'Krem', 'slug' => 'krem']]]);
        self::assertSame('Krem', $this->get('/products/1560', ['HTTP_ACCEPT_LANGUAGE' => 'pl'])['name']);

        $this->patch('1560', ['translations' => ['pl' => null]]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $polish = $this->get('/products/1560', ['HTTP_ACCEPT_LANGUAGE' => 'pl']);

        // Gone, so the locale chain answers with Czech and says so — which is exactly what a
        // product with no Polish translation looked like before it was ever added.
        self::assertSame('Kolagenový krém', $polish['name']);
        self::assertArrayHasKey('fallback', $polish);
    }

    /**
     * A locale that looks like a number crashed the create path and quietly succeeded on the
     * patch one. PHP coerces a numeric-string array key back to int, so carrying the locale
     * through an array key turned "1" into 1, and `translate(string $locale, …)` under
     * strict_types threw a TypeError — a 500 blaming the server for a request it should have
     * refused.
     *
     * Refused on both paths now, because it is not a locale in the first place: BCP 47 tags
     * start with letters.
     */
    #[Test]
    public function a_locale_that_is_not_a_language_tag_is_refused_on_both_paths(): void
    {
        // The create also lacks a default-locale translation, so it reports two problems; the
        // locale is the one this test is about.
        $created = $this->post(['price' => 100, 'translations' => ['1' => ['name' => 'a', 'slug' => 'b']]]);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertContains('/translations/1', self::pointersOf($created));

        $patched = $this->patch('1560', ['translations' => ['1' => ['name' => 'a', 'slug' => 'b']]]);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/translations/1', self::pointerOf($patched));
    }

    /**
     * A create that leaves the shop's default locale untranslated used to persist the product
     * and then 500 while rendering it — and every later GET of that product 500'd too, because
     * the read path treats a missing default translation as unrecoverable. A write that
     * permanently breaks the read endpoint is the worst outcome available, so it is refused
     * before anything is stored.
     */
    #[Test]
    public function a_create_without_the_default_locale_is_refused_rather_than_stored(): void
    {
        foreach ([
            'NONE' => [],
            'ONLY-PL' => ['pl' => ['name' => 'Krem', 'slug' => 'krem']],
        ] as $code => $translations) {
            $body = $this->post(['code' => $code, 'price' => 100, 'translations' => $translations]);

            self::assertSame(422, $this->client->getResponse()->getStatusCode(), $code);
            self::assertSame('/translations', self::pointerOf($body), $code);

            // Nothing was stored, which is the half that matters: a persisted product with no
            // readable translation cannot be fetched or fixed through this API.
            $this->client->request('GET', '/products/' . $code);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $code);
        }
    }

    /**
     * A well-formed BCP 47 tag longer than the column reached PostgreSQL and came back as
     * SQLSTATE[22001] — a 500 for a request that deserved a named field. `zh-cmn-Hans-CN` is a
     * real extended-language tag, so the shape check alone was not enough.
     */
    #[Test]
    public function a_language_tag_longer_than_the_column_is_refused_rather_than_fatal(): void
    {
        $body = $this->patch('1560', ['translations' => ['zh-cmn-Hans-CN' => ['name' => 'n', 'slug' => 'nnn']]]);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/request-field-invalid', $body['type']);
        // The pointer, not just the type: `request-field-invalid` is what a bad slug and a
        // blank name answer too, so without this the test would still pass on some *other*
        // failure if the length constraint were removed.
        self::assertSame('/translations/zh-cmn-Hans-CN/locale', self::pointerOf($body));
    }

    /**
     * The same wound from the other side, and worse: removing the shop locale's translation
     * left a product no GET could render — and because the listing renders every product, one
     * such row 500'd the whole collection endpoint, not just its own page.
     */
    #[Test]
    public function the_default_locale_cannot_be_removed_by_a_patch(): void
    {
        $body = $this->patch('1560', ['translations' => ['cs' => null]]);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/translations/cs', self::pointerOf($body));

        // The product is intact, and so is the listing that renders it.
        self::assertSame('Kolagenový krém', $this->get('/products/1560')['name']);

        $this->client->request('GET', '/products');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /**
     * The one place create and patch deliberately disagree. `null` means "remove this locale",
     * which is a no-op on a patch and meaningless on a create — so a create refuses it rather
     * than answering 201 for a locale the client believes it supplied.
     */
    #[Test]
    public function a_null_locale_is_refused_when_creating(): void
    {
        $body = $this->post(['price' => 100, 'translations' => ['cs' => null]]);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        // Two problems: the null locale, and the default translation it therefore lacks.
        self::assertContains('/translations/cs', self::pointersOf($body));
    }

    #[Test]
    public function removing_a_locale_that_was_never_translated_changes_nothing(): void
    {
        $this->patch('1560', ['translations' => ['pl' => null]]);

        // RFC 7386 defines removing an absent member as a no-op. Refusing it would make a
        // retried request fail where the first succeeded.
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('Kolagenový krém', $this->get('/products/1560')['name']);
    }

    /**
     * The failure this nearly shipped as a 200: a `translations` that is not an object names
     * no locales, so the loop applying them did nothing and the request reported success. A
     * client asking to remove every translation would have been told it worked.
     */
    #[Test]
    public function translations_that_are_not_an_object_are_refused(): void
    {
        foreach (['null' => null, 'a list' => [['name' => 'X']]] as $kind => $translations) {
            $this->patch('1560', ['translations' => $translations]);

            $body = ResponseBody::json($this->client->getResponse());

            self::assertSame(422, $this->client->getResponse()->getStatusCode(), $kind);
            self::assertSame('/translations', self::pointerOf($body), $kind);
        }

        // And the product is untouched, which is the point: a refused write changes nothing.
        self::assertSame('Kolagenový krém', $this->get('/products/1560')['name']);
    }

    /**
     * An empty object names no locale and changes nothing, which is a legitimate patch rather
     * than a mistake — and json_decode gives it the same empty PHP array as `[]`, so the
     * shape check has to let it through deliberately.
     */
    #[Test]
    public function an_empty_translations_object_is_a_no_op(): void
    {
        $patched = $this->patch('1560', ['translations' => new \stdClass()]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('Kolagenový krém', $patched['name']);
    }

    /**
     * The same silent no-op one level down, and it survived the first fix: `translations` was
     * a proper object, so the shape check passed, and only the locale's own value was wrong.
     */
    #[Test]
    public function a_locale_whose_value_is_not_an_object_is_refused(): void
    {
        $this->patch('1560', ['translations' => ['cs' => 'just a string']]);

        $body = ResponseBody::json($this->client->getResponse());

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/translations/cs', self::pointerOf($body));
        self::assertSame('Kolagenový krém', $this->get('/products/1560')['name']);
    }

    /**
     * `{}` names nothing and changes nothing, which is a legal patch — and one a client
     * generating patches from a diff sends whenever the diff is empty. It reached the reader
     * as an empty PHP array, indistinguishable from `[]`, and was refused as a JSON array.
     */
    #[Test]
    public function an_empty_patch_is_accepted_and_changes_nothing(): void
    {
        $patched = $this->patch('1560', []);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('Kolagenový krém', $patched['name']);
        self::assertSame(47000, $patched['price']);
    }

    #[Test]
    public function availability_is_writable_and_reaches_the_published_field(): void
    {
        $patched = $this->patch('1560', ['available' => false]);

        self::assertSame('out_of_stock', $patched['availability']);
        self::assertSame('in_stock', $this->patch('1560', ['available' => true])['availability']);
    }

    #[Test]
    public function patching_a_product_that_does_not_exist_is_a_404(): void
    {
        $this->patch('9999', ['price' => 100]);

        $body = ResponseBody::json($this->client->getResponse());

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/product-not-found', $body['type']);
        self::assertSame('9999', self::productCodeOf($body));
    }

    /**
     * A slug is unique per locale — it is an address, and two products cannot share one. The
     * constraint existed only as a database index, so a collision came back as SQLSTATE[23505]
     * and a 500, which is exactly what `Product::$code` carries a UniqueEntity to avoid.
     */
    #[Test]
    public function a_duplicate_slug_is_refused_before_the_unique_index_sees_it(): void
    {
        $created = $this->post([
            'code' => 'DUP-SLUG',
            'price' => 100,
            'translations' => ['cs' => ['name' => 'Jiný', 'slug' => 'kolagenovy-krem']],
        ]);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/request-field-invalid', $created['type']);

        // And a patch moving an existing product onto a taken slug, which is the same
        // collision reached from the other side.
        $other = new Product('7777', new Money(1000, 'CZK'), FixedClock::instant());
        $other->translate('cs', 'Druhý', 'druhy-produkt');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($other);
        $entityManager->flush();
        $entityManager->clear();

        $patched = $this->patch('7777', ['translations' => ['cs' => ['slug' => 'kolagenovy-krem']]]);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/request-field-invalid', $patched['type']);
    }

    #[Test]
    public function a_duplicate_code_is_refused_before_the_unique_index_sees_it(): void
    {
        $this->post([
            'code' => '1560',
            'price' => 10000,
            'translations' => ['cs' => ['name' => 'Duplikát', 'slug' => 'duplikat']],
        ]);

        $body = ResponseBody::json($this->client->getResponse());

        // A named field with a message an admin can act on, rather than SQLSTATE[23505] from
        // the driver as a 500.
        self::assertSame(422, $this->client->getResponse()->getStatusCode());

        // Two problems, not one, and both are true: the default variant takes its SKU from
        // the product code, so a duplicate code is also a duplicate SKU. Reporting only the
        // first would leave a client renaming the code and colliding again on the SKU it was
        // never told about.
        $pointers = self::pointersOf($body);

        self::assertContains('/code', $pointers);
        self::assertContains('/variants/0/sku', $pointers);
    }

    #[Test]
    public function put_is_refused_because_this_api_has_no_full_replacement(): void
    {
        $this->client->request(
            'PUT',
            '/products/1560',
            server: ['CONTENT_TYPE' => 'application/json'] + $this->credential,
            content: '{"price": 100}',
        );

        // An absent verb reads as "not built yet"; a refused one says the API has an opinion.
        // PUT's omission semantics are the opposite of the import's, and nothing at the HTTP
        // layer would make a client notice which it was getting (docs/write-api.md).
        self::assertSame(405, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function a_patch_must_arrive_as_merge_patch(): void
    {
        $this->client->request(
            'PATCH',
            '/products/1560',
            server: ['CONTENT_TYPE' => 'application/json'] + $this->credential,
            content: '{"price": 51000}',
        );

        $body = ResponseBody::json($this->client->getResponse());

        // The media type is what tells a client the omission rule without reading prose.
        // Accepting plain JSON would let one send a merge patch believing PUT semantics.
        self::assertSame(415, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/request-media-type-not-supported', $body['type']);
        self::assertSame('Content-Type', self::given($body, 'header'));
        self::assertSame(
            [self::MERGE_PATCH],
            self::expectedMediaTypes($body),
        );
    }

    #[Test]
    public function a_charset_on_the_content_type_does_not_refuse_the_body(): void
    {
        $this->client->request(
            'PATCH',
            '/products/1560',
            server: ['CONTENT_TYPE' => self::MERGE_PATCH . '; charset=utf-8'] + $this->credential,
            content: '{"price": 51000}',
        );

        // A parameter is not part of the media type, and a client naming a charset is being
        // more precise rather than sending something else.
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }


    /**
     * The JSON Pointer a single-problem body names, read as a string.
     *
     * A decoded body is `array<string, mixed>` all the way down, so every nested read is a
     * `mixed` the assertions cannot take. Narrowing here rather than at each call site keeps
     * the tests readable and the baseline empty — and a body missing the member fails with
     * the reason rather than with an offset error.
     *
     * @param array<string, mixed> $body
     */
    private static function pointerOf(array $body): string
    {
        return self::given($body, 'pointer');
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function givenValueOf(array $body): mixed
    {
        $given = self::givenOf($body);

        self::assertArrayHasKey('value', $given);

        return $given['value'];
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function given(array $body, string $member): string
    {
        $given = self::givenOf($body);

        self::assertArrayHasKey($member, $given);
        self::assertIsString($given[$member]);

        return $given[$member];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private static function givenOf(array $body): array
    {
        self::assertArrayHasKey('metadata', $body);
        self::assertIsArray($body['metadata']);
        self::assertArrayHasKey('given', $body['metadata']);
        self::assertIsArray($body['metadata']['given']);

        /** @var array<string, mixed> $given */
        $given = $body['metadata']['given'];

        return $given;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<mixed>
     */
    private static function expectedMediaTypes(array $body): array
    {
        self::assertArrayHasKey('metadata', $body);
        self::assertIsArray($body['metadata']);
        self::assertArrayHasKey('expected', $body['metadata']);
        self::assertIsArray($body['metadata']['expected']);
        self::assertArrayHasKey('allowed', $body['metadata']['expected']);
        self::assertIsList($body['metadata']['expected']['allowed']);

        return $body['metadata']['expected']['allowed'];
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function productCodeOf(array $body): string
    {
        self::assertArrayHasKey('metadata', $body);
        self::assertIsArray($body['metadata']);
        self::assertArrayHasKey('product', $body['metadata']);
        self::assertIsArray($body['metadata']['product']);
        self::assertArrayHasKey('code', $body['metadata']['product']);
        self::assertIsString($body['metadata']['product']['code']);

        return $body['metadata']['product']['code'];
    }

    /**
     * Every pointer named by a multi-failure body's `errors`.
     *
     * @param array<string, mixed> $body
     *
     * @return list<string>
     */
    private static function pointersOf(array $body): array
    {
        self::assertArrayHasKey('errors', $body);
        self::assertIsList($body['errors']);

        $pointers = [];

        foreach ($body['errors'] as $problem) {
            self::assertIsArray($problem);
            /** @var array<string, mixed> $problem */
            $pointers[] = self::pointerOf($problem);
        }

        return $pointers;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(array $body): array
    {
        $this->client->request(
            'POST',
            '/products',
            server: ['CONTENT_TYPE' => 'application/json'] + $this->credential,
            content: (string) \json_encode($body),
        );

        return ResponseBody::json($this->client->getResponse());
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function patch(string $code, array $body): array
    {
        $this->client->request(
            'PATCH',
            '/products/' . $code,
            server: ['CONTENT_TYPE' => self::MERGE_PATCH] + $this->credential,
            content: (string) \json_encode($body),
        );

        return ResponseBody::json($this->client->getResponse());
    }

    /**
     * @param array<string, string> $server
     *
     * @return array<string, mixed>
     */
    private function get(string $uri, array $server = []): array
    {
        $this->client->request('GET', $uri, server: $server);

        return ResponseBody::json($this->client->getResponse());
    }
}
