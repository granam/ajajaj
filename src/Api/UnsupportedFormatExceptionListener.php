<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Ajajaj\Api\Exceptions\ApiFormatNotSupported;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;

/**
 * Gives API Platform's format refusal this API's own vocabulary.
 *
 * Our routes raise ApiFormatNotSupported, which names the header at fault and lists what we can
 * serve in `metadata`. API Platform's operations refuse the same condition by throwing the
 * framework's bare NotAcceptableHttpException, rendered as a status-derived `not-acceptable`
 * with empty `metadata` and the supported types only in `detail` — prose RFC 9457 forbids
 * parsing. So one request got two unrelated types depending on which route answered it: the
 * exact divergence this module exists to remove, surviving in the one place it cannot be
 * prevented at the source.
 *
 * **Why translate here rather than refuse earlier.** *Which* media types are acceptable differs
 * per route family — a resource negotiates against `formats`, the documentation against
 * `docs_formats`, an error against `error_formats`. A listener imposing the resource list on
 * every route refuses the API's own documentation and its own error type, which is worse than
 * the inconsistency it set out to fix. API Platform is the only thing that knows which list
 * applied to a given route; what was missing was never the decision, only the vocabulary for
 * reporting it.
 *
 * The supported types are recovered from the exception's message because that is the only place
 * the framework puts them. That is ordinarily the thing this API tells clients never to do —
 * and it is why it happens exactly once, here, so that no *client* ever has to: the parsed
 * result is republished as `expected.allowed`, a member they can read. If the message ever
 * stops matching, the list is simply absent and the type, status and `given` still stand.
 */
readonly class UnsupportedFormatExceptionListener
{
    /**
     * Matches the message built by ApiPlatform\Metadata\Util\ContentNegotiationTrait, which has
     * had this wording since 2.x: `Requested format "x" is not supported. Supported MIME types
     * are "a", "b".`
     */
    private const string SUPPORTED_TYPES_PATTERN = '#Supported MIME types are "(?<types>.*)"\.\s*$#';

    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();

        // Only the framework's own bare refusal. Anything implementing ProvidesApiProblem has
        // already said what it is — including ApiVersionNotSupported, which extends the same
        // framework class, so a check for NotAcceptableHttpException alone rewrites a version
        // problem into a format one and undoes the distinction this module exists to draw.
        if (!$exception instanceof NotAcceptableHttpException || $exception instanceof ProvidesApiProblem) {
            return;
        }

        $request = $event->getRequest();

        $event->setThrowable(new ApiFormatNotSupported(
            $request->headers->get('Accept') ?? '',
            $this->supportedTypesIn($exception->getMessage()),
            $exception,
        ));
    }

    /**
     * @return list<string>
     */
    private function supportedTypesIn(string $message): array
    {
        if (\preg_match(self::SUPPORTED_TYPES_PATTERN, $message, $matches) !== 1) {
            return [];
        }

        return \array_values(\array_filter(\explode('", "', $matches['types'])));
    }
}
