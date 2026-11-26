<?php

declare(strict_types=1);

namespace Ajajaj\Api\Idempotency;

use Ajajaj\Api\Idempotency\Exceptions\IdempotencyKeyReused;
use Ajajaj\Api\Idempotency\Exceptions\IdempotencyKeyUnusable;
use Ajajaj\Api\Idempotency\Exceptions\RequestAlreadyInFlight;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Makes `Idempotency-Key` mean something, for every operation that accepts one.
 *
 * Transport-level rather than a check inside ProductWriteProcessor, and that is the decision
 * this class holds: replay protection is the same behaviour for every write endpoint, so the
 * next one inherits it without its author knowing this class exists — the same argument
 * ContentNegotiationListener and PermissionListener make about negotiation and authorization.
 * A per-processor implementation is one somebody eventually writes differently, and two
 * endpoints deduplicating by different rules is worse than one that does not deduplicate.
 *
 * **It runs below the firewall and below authorization**, so an anonymous or under-privileged
 * request never reserves a key. Otherwise a caller with no credential could lock an arbitrary
 * key for the whole retention window, and the legitimate holder's request would answer 423
 * until it expired — a denial of service costing one request.
 *
 * **Which operations accept a key is declared, not inferred from the method.** `POST` is the
 * case that needs it today, but "is this POST" is the wrong question: merge-patch is naturally
 * idempotent, so a PATCH needs no key *until* one computes a value from the current one — a
 * `+10%` bulk operation would — and that operation will want to declare itself rather than
 * having this listener grow a special case about which patches are safe.
 *
 * **A key is never reserved for a request that will not run.** Negotiation, authentication
 * and authorization all answer above this listener, so a 406, 401 or 403 leaves the key
 * untouched and the client's retry — once it has fixed the header or the credential — is a
 * first attempt rather than a replay of its own refusal.
 */
readonly class IdempotencyListener
{
    public const string HEADER = 'Idempotency-Key';

    /**
     * Stripe's cap, which is the number a client library is most likely to already respect. A
     * UUID is 36 characters and a ULID 26, so this refuses nothing anybody generates.
     */
    private const int MAXIMUM_KEY_LENGTH = 255;

    /**
     * The attribute the response half reads back, rather than a property on this service:
     * the kernel is resident under worker mode, so a key held on the service between the two
     * events is the *next* request's key — and the failure is silent, storing one request's
     * answer under another's key.
     */
    private const string RESERVED_KEY = '_ajajaj_idempotency_key';

    private const string RESERVED_FINGERPRINT = '_ajajaj_idempotency_fingerprint';

    /**
     * What travels back with a replay.
     *
     * Chosen rather than "all of them": `Date` and `Content-Length` describe *this* response,
     * so replaying them would stamp it with the original moment. What is kept is everything
     * still true later — the representation (`Content-Type`), the created resource's address
     * (`Location`), and the headers that make the response safe to hand a browser or a shared
     * cache.
     *
     * **Those last three are the ones a replay would otherwise silently lose.** API Platform
     * sets `Vary`, `X-Content-Type-Options` and `X-Frame-Options` while responding, and a
     * replay short-circuits the kernel before any of that runs — so the first answer carried
     * them and its retry did not. `Vary: Accept` is the one that does damage: without it a
     * shared cache may serve this entry to a client that asked for a different representation.
     * Found by probing the running endpoint and diffing the two responses, which is the only
     * way it shows up — every assertion about status and body passes either way.
     */
    private const array REPLAYED_HEADERS = [
        'Content-Type',
        'Location',
        'Vary',
        'Cache-Control',
        'X-Content-Type-Options',
        'X-Frame-Options',
    ];

    public function __construct(
        private IdempotencyStore $store,
        private ResourceMetadataCollectionFactoryInterface $resourceMetadata,
        private ?LoggerInterface $logger = null,
    ) {}

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $key = $this->keyOf($request);

        if ($key === null) {
            return;
        }

        $fingerprint = $this->fingerprintFor($request);
        $held = $this->store->reserve($key, $fingerprint);

        if ($held === null) {
            // The key is ours. Remember it so the response half can store the answer under
            // it, and so a request that dies can release it.
            $request->attributes->set(self::RESERVED_KEY, $key);
            $request->attributes->set(self::RESERVED_FINGERPRINT, $fingerprint);

            return;
        }

        // Someone else's request holds this key, and it was a different one. Refused rather
        // than replayed: answering the first request's response to a second, different
        // request would look like success while ignoring what was actually asked.
        if (!$held->matchesFingerprint($fingerprint)) {
            throw new IdempotencyKeyReused(self::HEADER, $key);
        }

        if ($held->isInFlight()) {
            throw new RequestAlreadyInFlight(self::HEADER, $key);
        }

        // A genuine repeat of a request that finished. Replaying its stored answer is the
        // whole point, and setting the response here short-circuits the kernel — so nothing
        // downstream runs, no product is created, and no code is drawn from the sequence.
        $event->setResponse($this->replay($held));
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $key = $request->attributes->get(self::RESERVED_KEY);
        $fingerprint = $request->attributes->get(self::RESERVED_FINGERPRINT);

        if (!\is_string($key) || !\is_string($fingerprint)) {
            return;
        }

        // Consumed, so a sub-request or a re-dispatch cannot store a second answer under the
        // same reservation.
        $request->attributes->remove(self::RESERVED_KEY);
        $request->attributes->remove(self::RESERVED_FINGERPRINT);

        $response = $event->getResponse();

        // Only an answer worth replaying is stored. A 5xx is the server's fault and a retry
        // should genuinely retry — storing it would make one transient failure permanent for
        // the whole retention window, which is the opposite of what the client asked for by
        // sending the header.
        //
        // A 4xx *is* stored, and that is deliberate rather than an oversight: the client's
        // request was refused on its merits, so the same request will be refused again, and
        // replaying the refusal is both honest and cheaper than re-validating it.
        // Recording the answer must never cost the client the answer, which is why both calls
        // are guarded and the request half's is not.
        //
        // `kernel.response` is dispatched with no try/catch of its own, so a throw here
        // replaces the response that was already built. With the store down that turns a
        // genuine 201 into a 503 saying the request "was not carried out" — while the product
        // exists — and the client's retry, finding no record, creates a second one. Refusing
        // up front is right because nothing has happened yet; refusing afterwards destroys
        // work that has.
        //
        // Deliberately swallowed rather than re-raised: a store that cannot record an answer
        // has failed at protecting the *next* request, not at producing this one. The cost is
        // that a retry may create a duplicate — the same cost as the outage itself — and the
        // alternative guarantees one.
        try {
            if (!$this->isReplayable($response->getStatusCode())) {
                $this->store->release($key, $fingerprint);

                return;
            }

            $recorded = $this->store->complete($key, IdempotencyRecord::completed(
                $fingerprint,
                $response->getStatusCode(),
                (string) $response->getContent(),
                $this->replayableHeaders($response),
            ));

            if (!$recorded) {
                // The key stopped being ours while the request ran — the reservation lapsed,
                // or the store evicted it. Nothing is wrong with this response; what is lost
                // is the protection for the *next* one, and a retry may now create a
                // duplicate. Worth a line, because otherwise that duplicate arrives with
                // nothing to explain it.
                $this->logger?->warning(
                    'An idempotent request finished after its reservation had gone, so its '
                    . 'outcome was not recorded and a retry may be carried out again.',
                    ['status' => $response->getStatusCode()],
                );
            }
        } catch (\Throwable $failure) {
            $this->logger?->warning(
                'Could not record the outcome of an idempotent request; a retry of it may be '
                . 'carried out again rather than replayed.',
                ['exception' => $failure, 'status' => $response->getStatusCode()],
            );
        }
    }

    /**
     * Whether an answer is one a retry should be given again.
     *
     * Stated as what *is* stored rather than as "not a 5xx", because the two differ for a
     * redirect and the difference is silent. A 2xx is what happened and a 4xx is a refusal on
     * the merits that will be repeated identically, so both are honest replies to a repeat. A
     * 5xx is the server's fault and a retry should genuinely retry — storing one would make a
     * single transient failure permanent for the whole retention window, which is the opposite
     * of what the client asked for. A 3xx is neither: it points somewhere, and where it points
     * can stop being true, so replaying one for a day would send a client to a stale place.
     */
    private function isReplayable(int $status): bool
    {
        return $status < Response::HTTP_MULTIPLE_CHOICES
            || ($status >= Response::HTTP_BAD_REQUEST && $status < Response::HTTP_INTERNAL_SERVER_ERROR);
    }

    private function replay(IdempotencyRecord $record): Response
    {
        \assert($record->status !== null && $record->body !== null);

        $response = new Response($record->body, $record->status, $record->headers);

        // Says the body was not produced by this request. Not a contract — a client must
        // behave identically either way, which is the point of a replay — but it is what lets
        // an operator tell a duplicate submission from a genuine one while reading logs.
        $response->headers->set('Idempotent-Replay', 'true');

        return $response;
    }

    /**
     * @return array<string, string>
     */
    private function replayableHeaders(Response $response): array
    {
        $headers = [];

        foreach (self::REPLAYED_HEADERS as $name) {
            $value = $response->headers->get($name);

            if ($value !== null) {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    /**
     * The key this request carries, if the operation it addresses accepts one.
     *
     * Absent header, or an operation that declares no idempotency, both mean "not our
     * business" — the header is optional, and an endpoint that never declared it must not
     * start behaving differently because a client sent one.
     */
    private function keyOf(Request $request): ?string
    {
        $key = $request->headers->get(self::HEADER);

        // An absent header is no key, and so is a blank one — which is the case that matters,
        // because curl and several clients emit an empty header for an unset variable.
        // Treating that as a key would make every client sending one share a single key, so
        // the next such request from anywhere would be refused as a reuse, or replayed
        // somebody else's response.
        if ($key === null || \trim($key) === '') {
            return null;
        }

        $operation = $this->operationOf($request);

        if ($operation === null) {
            return null;
        }

        if (($operation->getExtraProperties()[AcceptsIdempotencyKey::KEY] ?? false) !== true) {
            return null;
        }

        // Refused rather than truncated or hashed, because both of those silently merge two
        // keys a client meant to keep apart. The bound exists at all because the value is
        // client-supplied and becomes a store key, is echoed into two published problem
        // bodies, and is otherwise limited only by the server's header size — so a client
        // could spend a megabyte of the store per request. 255 is Stripe's cap, and printable
        // ASCII is what a key generated as a UUID or a ULID already is.
        if (\strlen($key) > self::MAXIMUM_KEY_LENGTH || \preg_match('/^[\x21-\x7e]+$/', $key) !== 1) {
            throw new IdempotencyKeyUnusable(self::HEADER, $key, self::MAXIMUM_KEY_LENGTH);
        }

        return $key;
    }

    /**
     * What this request is, for telling a repeat from a different request reusing a key.
     *
     * Public so a test can reserve a key the way a real request would, rather than
     * reproducing this formula beside it. That reproduction is not hypothetical: it existed,
     * and the day the media type joined the hash the copies kept agreeing with the *old*
     * rule — so two tests reported a reused key where the code was correctly reporting one in
     * flight, and the tests were wrong while looking right. What a repeat *is* is part of this
     * class's contract, so answering it is not a concession to testing.
     *
     * Method, path and body — the three things that decide what a write does. The
     * *credential* is deliberately not part of it: a key is claimed after authorization, so
     * two accounts cannot race for one key without one of them already being refused, and
     * folding the token in would make a client that rotated its credential mid-retry create a
     * second product.
     *
     * Hashed rather than stored whole, because the body is arbitrarily large and a store is
     * not the place to keep a copy of every write.
     */
    public function fingerprintFor(Request $request): string
    {
        return \hash('sha256', \implode("\0", [
            $request->getMethod(),
            $request->getPathInfo(),
            // The media type is part of what the request *is*, not decoration on it: this API
            // makes `application/merge-patch+json` mean "an omitted member is preserved" and
            // plain JSON mean something else, so the same bytes under two types are two
            // requests. Latent while a create accepts one type, and a silent wrong replay the
            // day one accepts two.
            (string) $request->headers->get('Content-Type'),
            $request->getContent(),
        ]));
    }

    private function operationOf(Request $request): ?HttpOperation
    {
        $resourceClass = $request->attributes->get('_api_resource_class');
        $operationName = $request->attributes->get('_api_operation_name');

        if (!\is_string($resourceClass) || !\is_string($operationName)) {
            return null;
        }

        $operation = $this->resourceMetadata->create($resourceClass)->getOperation($operationName);

        return $operation instanceof HttpOperation ? $operation : null;
    }
}
