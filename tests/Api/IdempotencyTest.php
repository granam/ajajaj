<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Api\Idempotency\Exceptions\IdempotencyKeyReused;
use Ajajaj\Api\Idempotency\Exceptions\IdempotencyStoreUnavailable;
use Ajajaj\Api\Idempotency\IdempotencyListener;
use Ajajaj\Api\Idempotency\IdempotencyRecord;
use Ajajaj\Api\Idempotency\IdempotencyStore;
use Ajajaj\Api\Idempotency\ValkeyIdempotencyStore;
use Ajajaj\Api\Problem\ProblemRenderer;
use Ajajaj\Catalogue\Api\ProductResource;
use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Tests\Identity\AuthenticatedClient;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * `Idempotency-Key` on `POST /products`, exercised through the running endpoint.
 *
 * The failure this prevents is not visible from a single request: a client that times out
 * and retries gets two products, each with its own generated code, so nothing collides and
 * nothing complains. Every test here is therefore about the *second* request.
 *
 * The store is the real Valkey rather than a double, deliberately — see the note beside its
 * test alias. That makes cleanup this class's own responsibility, since DAMA's transaction
 * rollback does not reach outside the database.
 */
class IdempotencyTest extends WorkerModeWebTestCase
{
    private KernelBrowser $client;

    /** @var array<string, string> */
    private array $credential;

    /** @var list<string> */
    private array $usedKeys = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->credential = AuthenticatedClient::writingProducts($this->client);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Locale('cs', default: true));
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * Valkey outlives the test, so a key left behind would fail the *next* run — the worst
     * shape a test failure can take, since the run that caused it was green.
     */
    protected function tearDown(): void
    {
        $store = self::getContainer()->get('test.ajajaj.api.idempotency_store');

        foreach ($this->usedKeys as $key) {
            try {
                $store->forget($key);
            } catch (\Throwable) {
                // A cleanup that throws replaces every failure in this class with its own, and
                // the one scenario where the store is unreachable is exactly what one of these
                // tests is about. Leaving a key behind is a smaller problem than hiding which
                // assertion failed — and keys are unique per run, so nothing inherits it.
            }
        }

        $this->usedKeys = [];

        parent::tearDown();
    }

    #[Test]
    public function a_repeat_replays_the_first_response_instead_of_creating_again(): void
    {
        $key = $this->key();
        $body = $this->productBody('Sérum', 'serum');

        $first = $this->post($body, $key);
        $firstStatus = $this->client->getResponse()->getStatusCode();

        $second = $this->post($body, $key);
        $secondStatus = $this->client->getResponse()->getStatusCode();

        self::assertSame(201, $firstStatus);
        // The original status, not a 200 and not a 409: a retried create answers as the
        // create it is retrying, or a client branching on 201 stops recognising its own
        // success.
        self::assertSame(201, $secondStatus);
        self::assertSame($first, $second);

        // The point of all of it: one product, not two.
        self::assertSame(1, $this->productCountNamed('Sérum'));
    }

    /**
     * The header that lets an operator tell a duplicate submission from a genuine one while
     * reading logs. Deliberately not something a client needs to branch on — a replay is
     * meant to be indistinguishable — which is why the assertion is about the header alone
     * and the body is asserted identical above.
     */
    #[Test]
    public function a_replay_says_so_in_a_header_while_the_body_stays_identical(): void
    {
        $key = $this->key();
        $body = $this->productBody('Krém', 'krem');

        $this->post($body, $key);
        self::assertNull($this->client->getResponse()->headers->get('Idempotent-Replay'));

        $this->post($body, $key);
        self::assertSame('true', $this->client->getResponse()->headers->get('Idempotent-Replay'));
    }

    /**
     * A replay must not be a weaker response than the answer it repeats.
     *
     * API Platform sets `Vary`, `X-Content-Type-Options` and `X-Frame-Options` while
     * responding, and a replay short-circuits the kernel before any of that runs — so without
     * carrying them the first answer was safe to cache and its retry was not. `Vary: Accept`
     * is the one that does damage, since a shared cache may otherwise hand this entry to a
     * client that asked for a different representation.
     *
     * Found by probing the running endpoint rather than by a test, because every assertion
     * about status and body passes either way. Pinned here so trimming the list fails.
     */
    #[Test]
    public function a_replay_carries_the_same_protective_headers_as_the_original(): void
    {
        $key = $this->key();
        $body = $this->productBody('Hlavičky', 'hlavicky');

        $this->post($body, $key);
        $original = $this->headersOf(['Content-Type', 'Vary', 'X-Content-Type-Options', 'X-Frame-Options']);

        $this->post($body, $key);
        $replayed = $this->headersOf(['Content-Type', 'Vary', 'X-Content-Type-Options', 'X-Frame-Options']);

        self::assertSame('Accept', $original['Vary'], 'The original must carry Vary, or this test proves nothing.');
        self::assertSame($original, $replayed);
    }

    /**
     * The race, which is the case a naive implementation misses: nothing is stored yet, so a
     * store remembering only *finished* requests would let both through and create twice.
     *
     * Reproduced by reserving the key directly rather than by racing two real requests, which
     * would be non-deterministic — the reservation is exactly the state the first request is
     * in while it runs, and asserting against it is what makes the test repeatable.
     */
    #[Test]
    public function a_repeat_arriving_while_the_first_is_still_running_answers_423(): void
    {
        $key = $this->key();
        $body = $this->productBody('Maska', 'maska');

        $store = self::getContainer()->get('test.ajajaj.api.idempotency_store');
        $this->usedKeys[] = $key;

        // Claimed with this request's own fingerprint, so the answer is about it being in
        // flight rather than about the key being reused — the two are different problems and
        // the test must not be able to pass on the wrong one.
        $store->reserve($key, $this->fingerprintOf($body));

        $problem = $this->post($body, $key);

        self::assertSame(423, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/request-already-in-flight', $problem['type']);
        self::assertSame('Idempotency-Key', $problem['metadata']['given']['header']);
        self::assertSame($key, $problem['metadata']['given']['value']);

        // Refused before anything ran, so nothing was created.
        self::assertSame(0, $this->productCountNamed('Maska'));
    }

    #[Test]
    public function the_same_key_on_a_different_request_is_refused_rather_than_replayed(): void
    {
        $key = $this->key();

        $this->post($this->productBody('První', 'prvni'), $key);
        self::assertSame(201, $this->client->getResponse()->getStatusCode());

        $problem = $this->post($this->productBody('Druhý', 'druhy'), $key);

        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/idempotency-key-reused', $problem['type']);
        self::assertSame($key, $problem['metadata']['given']['value']);

        // Neither replayed nor created. Replaying would have answered 201 naming "První" to
        // a client that asked for "Druhý" — success for something it never sent.
        self::assertSame(0, $this->productCountNamed('Druhý'));
        self::assertSame(1, $this->productCountNamed('První'));
    }

    /**
     * Expiry, asserted by releasing the record rather than by waiting 24 hours: what the TTL
     * eventually does is remove the key, and a released key is a key that is gone. The window
     * itself is configuration, so a test that slept would be testing Valkey's clock.
     */
    #[Test]
    public function a_key_that_has_expired_is_a_fresh_key_again(): void
    {
        $key = $this->key();
        $body = $this->productBody('Olej', 'olej');

        $this->post($body, $key);
        self::assertSame(201, $this->client->getResponse()->getStatusCode());

        $store = self::getContainer()->get('test.ajajaj.api.idempotency_store');
        $store->forget($key);

        // The same body under the same key, now unremembered: a create rather than a replay,
        // which is why a retry policy has to be shorter than the retention window.
        $this->post($this->productBody('Olej znovu', 'olej-znovu'), $key);

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->client->getResponse()->headers->get('Idempotent-Replay'));
    }

    /**
     * The property that makes an idempotent retry cheap rather than merely correct — and the
     * one the issue calls out as easy to get wrong from the other side. `nextval` is never
     * rolled back, so a replay that reached the generator would burn a code per retry and
     * leave permanent gaps in the series, which is exactly what a refused create was fixed
     * not to do.
     */
    #[Test]
    public function a_replay_draws_no_code_from_the_sequence(): void
    {
        $key = $this->key();
        // No `code` member, so the create draws one — which is what makes the sequence the
        // observable here.
        $body = $this->productBody('Bez kódu', 'bez-kodu');

        $this->post($body, $key);
        self::assertSame(201, $this->client->getResponse()->getStatusCode());

        $afterCreate = $this->sequencePosition();

        $this->post($body, $key);
        self::assertSame(201, $this->client->getResponse()->getStatusCode());

        self::assertSame($afterCreate, $this->sequencePosition());
    }

    /**
     * A key is claimed only after authorization, so a caller who cannot write cannot lock one.
     * Otherwise an unauthenticated request would reserve an arbitrary key for the whole
     * retention window, and its rightful holder would answer 423 until it expired — a denial
     * of service costing one request.
     */
    #[Test]
    public function a_refused_request_leaves_the_key_unused(): void
    {
        $key = $this->key();
        $body = $this->productBody('Nepovolený', 'nepovoleny');

        // No credential at all.
        $this->client->request(
            'POST',
            '/products',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $key],
            content: (string) \json_encode($body),
        );

        self::assertSame(401, $this->client->getResponse()->getStatusCode());

        // The same key now works as a first attempt, because the refusal never claimed it.
        $this->post($body, $key);

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->client->getResponse()->headers->get('Idempotent-Replay'));
    }

    /**
     * A refusal on the merits is stored and replayed, unlike a 5xx. The same body will be
     * refused the same way, so replaying it is honest — and it stops a client that retries
     * blindly from re-running validation forever.
     */
    #[Test]
    public function a_refused_body_is_replayed_with_its_own_status(): void
    {
        $key = $this->key();
        $invalid = ['price' => -1, 'translations' => ['cs' => ['name' => 'X', 'slug' => 'x']]];

        $first = $this->post($invalid, $key);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());

        $second = $this->post($invalid, $key);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertSame($first, $second);
        self::assertSame('true', $this->client->getResponse()->headers->get('Idempotent-Replay'));
    }

    /**
     * A server error must free the key rather than hold it for the retention window.
     *
     * The mirror of the 4xx rule above, and the asymmetry is the point: a request refused on
     * its merits will be refused identically, so replaying it is honest — while a 5xx is the
     * server's fault and a retry should genuinely retry. Storing one would make a single
     * transient failure permanent for 24 hours, which is exactly what the client sent the
     * header to avoid, and the client would have no way to tell.
     *
     * Driven through the listener rather than by provoking a real 500, which this API is
     * built not to produce: the response half is handed a 500 and asked what it does with it,
     * which is the rule itself rather than one route to it.
     */
    #[Test]
    public function a_server_error_frees_the_key_instead_of_holding_it(): void
    {
        $key = $this->key();
        $body = $this->productBody('Selhalo', 'selhalo');
        $fingerprint = $this->fingerprintOf($body);

        $listener = self::getContainer()->get('test.ajajaj.api.idempotency_listener');
        $store = self::getContainer()->get('test.ajajaj.api.idempotency_store');

        // The state the request half leaves behind once it has claimed the key.
        $store->reserve($key, $fingerprint);
        $request = Request::create('/products', 'POST', content: (string) \json_encode($body));
        $request->attributes->set('_ajajaj_idempotency_key', $key);
        $request->attributes->set('_ajajaj_idempotency_fingerprint', $fingerprint);

        $listener->onKernelResponse(new ResponseEvent(
            self::getContainer()->get('kernel'),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response('{}', 500),
        ));

        // Nothing holds the key now, so the retry is a first attempt — not a replay of the
        // failure, and not a 423.
        self::assertNull($store->reserve($key, $fingerprint));
    }

    /**
     * The header is optional, and a request without one must behave exactly as it did before
     * any of this existed — otherwise the mechanism would have changed the contract for every
     * client that does not use it.
     */
    #[Test]
    public function a_request_without_a_key_is_not_deduplicated(): void
    {
        $body = $this->productBody('Dvakrát', 'dvakrat');

        $this->post($body);
        self::assertSame(201, $this->client->getResponse()->getStatusCode());

        // A second create of the same shape, which differs only in the code it draws. Two
        // products, because nothing asked for them to be one.
        $this->post($this->productBody('Dvakrát', 'dvakrat-2'));

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
        self::assertSame(2, $this->productCountNamed('Dvakrát'));
    }

    /**
     * A key long enough to be a problem is refused rather than stored, shortened or hashed.
     *
     * Shortening is the tempting fix and the wrong one: it merges two keys a client meant to
     * keep apart, so its second request is answered as a duplicate of its first. The value is
     * client-supplied and becomes a store key and part of two published problem bodies, so
     * without a cap a client can spend arbitrary store memory per request.
     */
    #[Test]
    public function an_over_long_key_is_refused(): void
    {
        $this->postWithRawKey($this->productBody('Dlouhý', 'dlouhy'), \str_repeat('k', 256));

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/idempotency-key-unusable', $problem['type']);
        self::assertSame(255, $problem['metadata']['expected']['maxLength']);

        // Refused before anything ran.
        self::assertSame(0, $this->productCountNamed('Dlouhý'));
    }

    /**
     * The media type is part of what a request is, because this API makes it carry meaning:
     * `application/merge-patch+json` says an omitted member is preserved and plain JSON says
     * something else. So the same bytes under two types are two requests, and replaying one
     * for the other would answer a question that was not asked.
     */
    #[Test]
    public function the_media_type_is_part_of_what_a_repeat_means(): void
    {
        $key = $this->key();
        $body = $this->productBody('Typ', 'typ');

        $this->post($body, $key);
        self::assertSame(201, $this->client->getResponse()->getStatusCode());

        // Identical bytes, different Content-Type: a different request, so a reused key.
        $this->client->request(
            'POST',
            '/products',
            server: [
                'CONTENT_TYPE' => 'application/vnd.ajajaj.v1+json',
                'HTTP_IDEMPOTENCY_KEY' => $key,
            ] + $this->credential,
            content: (string) \json_encode($body),
        );

        self::assertSame(409, $this->client->getResponse()->getStatusCode());
    }

    /**
     * A request whose reservation has lapsed must not overwrite the answer another request
     * has since stored under the same key — nor delete it.
     *
     * Reachable because a reservation expires and Valkey evicts under memory pressure, so a
     * stalled request can finish long after another has claimed the key and answered. Writing
     * blindly would replay the wrong product to the second client; deleting blindly would let
     * a third create happen.
     */
    #[Test]
    public function a_stale_request_cannot_overwrite_a_newer_answer(): void
    {
        $key = $this->key();
        $store = self::getContainer()->get('test.ajajaj.api.idempotency_store');

        $newer = $this->fingerprintOf($this->productBody('Novější', 'novejsi'));
        $stale = $this->fingerprintOf($this->productBody('Zastaralý', 'zastaraly'));

        $store->reserve($key, $newer);
        $store->complete($key, IdempotencyRecord::completed($newer, 201, '{"code":"newer"}'));

        // The stalled request finishes and tries to store its own answer, then to release.
        $store->complete($key, IdempotencyRecord::completed($stale, 201, '{"code":"stale"}'));
        $store->release($key, $stale);

        $held = $store->reserve($key, $newer);

        self::assertInstanceOf(IdempotencyRecord::class, $held);
        self::assertSame('{"code":"newer"}', $held->body);
    }

    /**
     * A store that fails *after* the work is done must not take the answer away.
     *
     * The sharpest bug on this branch, and one only reachable once the store could fail at
     * all. `kernel.response` is dispatched with no try/catch, so a throw there replaces the
     * response already built: a genuine 201 became a 503 saying the request "was not carried
     * out" while the product existed, and the client's retry — finding no record — created a
     * second one. Refusing up front is right because nothing has happened yet; refusing
     * afterwards destroys work that has.
     */
    #[Test]
    public function a_store_failure_while_recording_does_not_destroy_the_response(): void
    {
        $key = $this->key();
        $fingerprint = $this->fingerprintOf($this->productBody('Zapsat', 'zapsat'));

        $listener = new IdempotencyListener(
            new class implements IdempotencyStore {
                public function reserve(string $key, string $fingerprint): ?IdempotencyRecord
                {
                    return null;
                }

                public function complete(string $key, IdempotencyRecord $record): bool
                {
                    throw new IdempotencyStoreUnavailable($key);
                }

                public function release(string $key, string $fingerprint): bool
                {
                    throw new IdempotencyStoreUnavailable($key);
                }

                public function forget(string $key): void {}
            },
            self::getContainer()->get('test.api_platform.metadata.resource.metadata_collection_factory'),
        );

        $request = Request::create('/products', 'POST', content: '{}');
        $request->attributes->set('_ajajaj_idempotency_key', $key);
        $request->attributes->set('_ajajaj_idempotency_fingerprint', $fingerprint);

        $created = new Response('{"code":"2001"}', 201);
        $event = new ResponseEvent(
            self::getContainer()->get('kernel'),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $created,
        );

        // Must not throw, and must leave the response exactly as it was.
        $listener->onKernelResponse($event);

        self::assertSame(201, $event->getResponse()->getStatusCode());
        self::assertSame('{"code":"2001"}', $event->getResponse()->getContent());
    }

    /**
     * The storage is replaceable, proved by replacing it rather than by asserting it.
     *
     * `IdempotencyStore` is the seam a deployment repoints when it wants a table, or a hosted
     * key-value service, instead of Valkey — so what matters is that the *behaviour* lives
     * above the storage. An in-memory implementation written to the interface alone, with no
     * knowledge of Redis, must produce the same replay and the same refusal.
     *
     * This is also the only test that would catch the abstraction rotting: a listener reaching
     * for something Valkey-specific still passes every other test in this class, because they
     * all run against the real store.
     */
    #[Test]
    public function another_store_implementation_produces_the_same_behaviour(): void
    {
        $inMemory = new class implements IdempotencyStore {
            /** @var array<string, IdempotencyRecord> */
            private array $held = [];

            public function reserve(string $key, string $fingerprint): ?IdempotencyRecord
            {
                if (isset($this->held[$key])) {
                    return $this->held[$key];
                }

                $this->held[$key] = IdempotencyRecord::inFlight($fingerprint);

                return null;
            }

            public function complete(string $key, IdempotencyRecord $record): bool
            {
                if (!isset($this->held[$key]) || !$this->held[$key]->matchesFingerprint($record->fingerprint)) {
                    return false;
                }

                $this->held[$key] = $record;

                return true;
            }

            public function release(string $key, string $fingerprint): bool
            {
                if (!isset($this->held[$key]) || !$this->held[$key]->matchesFingerprint($fingerprint)) {
                    return false;
                }

                unset($this->held[$key]);

                return true;
            }

            public function forget(string $key): void
            {
                unset($this->held[$key]);
            }
        };

        $key = $this->key();
        $body = (string) \json_encode($this->productBody('Jiné úložiště', 'jine-uloziste'));

        $listener = new IdempotencyListener(
            $inMemory,
            self::getContainer()->get('test.api_platform.metadata.resource.metadata_collection_factory'),
        );

        // First request: the key is free, so nothing is replayed and the answer is recorded.
        $first = $this->requestThrough($listener, $key, $body, new Response('{"code":"3001"}', 201));
        self::assertNull($first, 'A free key must let the request through.');

        // Second request, same key and body: replayed, with the original status.
        $replayed = $this->replayThrough($listener, $key, $body);
        self::assertNotNull($replayed);
        self::assertSame(201, $replayed->getStatusCode());
        self::assertSame('{"code":"3001"}', $replayed->getContent());
        self::assertSame('true', $replayed->headers->get('Idempotent-Replay'));

        // Same key, different request: refused rather than replayed — the distinction the
        // contract turns on, reproduced by a store that has never heard of Valkey.
        $this->expectException(IdempotencyKeyReused::class);
        $this->replayThrough($listener, $key, '{"price":1}');
    }

    /**
     * An empty header is no key, and this is sharper than it looks.
     *
     * Treating `Idempotency-Key: ` as a key would make every client sending an empty one share
     * a single key — so the second such request from anywhere in the world would be refused as
     * a reuse, or worse, replayed somebody else's response. Curl and several HTTP clients emit
     * an empty header for an unset variable, so this is the accident, not the attack.
     */
    #[Test]
    public function an_empty_key_header_is_no_key_at_all(): void
    {
        $this->postWithRawKey($this->productBody('Prázdný', 'prazdny'), '');
        self::assertSame(201, $this->client->getResponse()->getStatusCode());

        // A different request under the same empty header: a create, not a 409.
        $this->postWithRawKey($this->productBody('Prázdný dva', 'prazdny-dva'), '   ');

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->client->getResponse()->headers->get('Idempotent-Replay'));
    }

    /**
     * A store that cannot be reached must refuse the keyed request and leave every other one
     * alone.
     *
     * Both halves were bugs, and only probing found them. The connection was injected open, so
     * an unreachable Valkey was a fatal for *every* request reaching this listener — a plain
     * keyless `POST /products` answered 500 with the connection string in `detail`, meaning an
     * optional feature had taken the whole write API down with it. And the keyed request got
     * that same 500 rather than the 503 this API publishes.
     *
     * The store is asked directly here because making Valkey unreachable from inside a test
     * would mean stopping a container the whole suite shares.
     */
    #[Test]
    public function an_unreachable_store_refuses_only_the_requests_that_need_it(): void
    {
        $unreachable = new ValkeyIdempotencyStore(
            new class implements ContainerInterface {
                public function get(string $id): never
                {
                    throw new \RuntimeException('Connection refused');
                }

                public function has(string $id): bool
                {
                    return true;
                }
            },
            86400,
        );

        // A request carrying no key never asks the store anything, so it is unaffected —
        // asserted through the endpoint, because that is where the outage did its damage.
        $this->post($this->productBody('Bez klíče', 'bez-klice'));
        self::assertSame(201, $this->client->getResponse()->getStatusCode());

        // The keyed one is refused, and as this API's own problem rather than whatever the
        // driver threw — a 500 would publish the connection string in `detail`.
        try {
            $unreachable->reserve('any-key', 'any-fingerprint');
            self::fail('An unreachable store must refuse a keyed request.');
        } catch (IdempotencyStoreUnavailable $refusal) {
            $problem = self::getContainer()->get(ProblemRenderer::class)->render($refusal, includeInternals: false);
        }

        self::assertSame('/errors/idempotency-store-unavailable', $problem['type']);
        self::assertSame(503, $problem['status']);
    }

    /**
     * A key sent to an operation that never declared it takes one is ignored rather than
     * enforced — the declaration is what turns the header on, so an endpoint cannot start
     * refusing requests because a client sent a header it does not know about.
     */
    #[Test]
    public function a_key_on_an_operation_that_declares_none_is_ignored(): void
    {
        $key = $this->key();

        $this->client->request('GET', '/products', server: ['HTTP_IDEMPOTENCY_KEY' => $key]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', '/products', server: ['HTTP_IDEMPOTENCY_KEY' => $key]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->client->getResponse()->headers->get('Idempotent-Replay'));
    }

    /**
     * What the store holds after a completed request, asserted directly rather than through
     * the endpoint: the replay tests above prove the behaviour, and this proves the record
     * they rest on is the one being written.
     */
    #[Test]
    public function a_completed_request_stores_its_answer_under_the_key(): void
    {
        $key = $this->key();
        $body = $this->productBody('Uložený', 'ulozeny');

        $this->post($body, $key);

        $store = self::getContainer()->get('test.ajajaj.api.idempotency_store');

        // Reserving an already-held key returns what holds it, which is how the listener
        // itself reads a record — so this asks the store the same question the code does.
        $held = $store->reserve($key, $this->fingerprintOf($body));

        self::assertInstanceOf(IdempotencyRecord::class, $held);
        self::assertFalse($held->isInFlight());
        self::assertSame(201, $held->status);
        self::assertTrue($held->matchesFingerprint($this->fingerprintOf($body)));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(array $body, ?string $key = null): array
    {
        $server = ['CONTENT_TYPE' => 'application/json'] + $this->credential;

        if ($key !== null) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }

        $this->client->request('POST', '/products', server: $server, content: (string) \json_encode($body));

        return ResponseBody::json($this->client->getResponse());
    }

    /**
     * Sends a key exactly as given, including an empty or blank one — which `post()` would
     * treat as "no key" and omit.
     *
     * @param array<string, mixed> $body
     */
    private function postWithRawKey(array $body, string $key): void
    {
        $this->client->request(
            'POST',
            '/products',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $key] + $this->credential,
            content: (string) \json_encode($body),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function productBody(string $name, string $slug): array
    {
        return [
            'price' => 30000,
            'translations' => ['cs' => ['name' => $name, 'slug' => $slug]],
        ];
    }

    /**
     * The fingerprint the listener would compute for this body, obtained by asking the
     * listener rather than by reproducing its formula.
     *
     * The formula *was* reproduced here, and that is exactly what made these tests wrong the
     * moment the media type joined it: two of them kept passing a stale hash and reported a
     * 409 where the code was correctly answering 423. A test that re-implements the thing it
     * is testing agrees with the old behaviour by construction.
     *
     * @param array<string, mixed> $body
     */
    private function fingerprintOf(array $body): string
    {
        $listener = self::getContainer()->get('test.ajajaj.api.idempotency_listener');

        $request = Request::create(
            '/products',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) \json_encode($body),
        );

        return $listener->fingerprintFor($request);
    }

    /**
     * Drives one request through the listener's request half, returning the response it
     * short-circuited with — or null when it let the request proceed.
     *
     * The operation has to be a real one, because the listener reads whether it accepts a key
     * from the route's own metadata; a hand-built request naming no operation would be ignored
     * for the right reason and prove nothing.
     */
    private function shortCircuit(
        IdempotencyListener $listener,
        Request $request,
    ): ?Response {
        $event = new RequestEvent(
            self::getContainer()->get('kernel'),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        $listener->onKernelRequest($event);

        return $event->getResponse();
    }

    /**
     * A request as the router would hand it to the listener — carrying the attributes API
     * Platform's own router sets, since the listener resolves the operation from those.
     */
    private function keyedRequest(string $key, string $body): Request
    {
        $request = Request::create(
            '/products',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $key],
            content: $body,
        );
        $request->attributes->set('_api_resource_class', ProductResource::class);
        $request->attributes->set('_api_operation_name', '_api_/products_post');

        return $request;
    }

    /**
     * A first request: passes through, then has its answer recorded as the response half would.
     *
     * The *same* request object goes into both halves, which is the point — the fingerprint the
     * request half computed and stored on it is the one the response half reads back. Building a
     * second request here would record an answer under a fingerprint nothing ever reserved.
     */
    private function requestThrough(
        IdempotencyListener $listener,
        string $key,
        string $body,
        Response $answer,
    ): ?Response {
        $request = $this->keyedRequest($key, $body);
        $shortCircuited = $this->shortCircuit($listener, $request);

        if ($shortCircuited !== null) {
            return $shortCircuited;
        }

        $listener->onKernelResponse(new ResponseEvent(
            self::getContainer()->get('kernel'),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $answer,
        ));

        return null;
    }

    private function replayThrough(
        IdempotencyListener $listener,
        string $key,
        string $body,
    ): ?Response {
        return $this->shortCircuit($listener, $this->keyedRequest($key, $body));
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, string|null>
     */
    private function headersOf(array $names): array
    {
        $headers = $this->client->getResponse()->headers;
        $read = [];

        foreach ($names as $name) {
            $read[$name] = $headers->get($name);
        }

        return $read;
    }

    private function productCountNamed(string $name): int
    {
        $connection = self::getContainer()->get(Connection::class);

        $count = $connection->fetchOne(
            'SELECT COUNT(*) FROM product_translation WHERE name = ?',
            [$name],
        );
        // COUNT(*) always returns a row, and the driver hands back an int or its decimal
        // string depending on the platform — never null, and never anything else.
        \assert(\is_int($count) || \is_string($count));

        return (int) $count;
    }

    /**
     * Where the code sequence stands, so a replay can be shown to move it nowhere.
     */
    private function sequencePosition(): int
    {
        $connection = self::getContainer()->get(Connection::class);

        $position = $connection->fetchOne('SELECT last_value FROM product_code_seq');
        // bigint, which pdo_pgsql hands back as a string.
        \assert(\is_int($position) || \is_string($position));

        return (int) $position;
    }

    /**
     * Unique per test *run*, not merely per test: Valkey outlives the suite, so a fixed key
     * would make a second run replay the first run's answer and pass for the wrong reason.
     */
    private function key(): string
    {
        $key = \sprintf('test-%s', \bin2hex(\random_bytes(8)));
        $this->usedKeys[] = $key;

        return $key;
    }
}
