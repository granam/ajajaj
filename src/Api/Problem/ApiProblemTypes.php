<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\Api\Exceptions\ApiFormatNotSupported;
use Ajajaj\Api\Exceptions\ApiVersionNotAvailable;
use Ajajaj\Api\Exceptions\ApiVersionNotSupported;
use Ajajaj\Api\Idempotency\Exceptions\IdempotencyKeyReused;
use Ajajaj\Api\Idempotency\Exceptions\IdempotencyKeyUnusable;
use Ajajaj\Api\Idempotency\Exceptions\IdempotencyStoreUnavailable;
use Ajajaj\Api\Idempotency\Exceptions\RequestAlreadyInFlight;
use Ajajaj\Api\MergePatch\Exceptions\RequestBodyUnreadable;
use Ajajaj\Api\MergePatch\Exceptions\RequestMediaTypeNotSupported;
use Ajajaj\Api\RateLimit\Exceptions\RateLimitExceeded;
use Ajajaj\Exceptions\RequestFieldInvalid;
use Ajajaj\Exceptions\RequestHasSeveralProblems;

/** The one place the API's own problem types are named. Editing a name changes the public API. */
readonly class ApiProblemTypes implements DeclaresProblemTypes
{
    public function problemTypes(): array
    {
        return [
            ApiFormatNotSupported::class => new ProblemType('api-format-not-supported', 'API format not supported'),
            ApiVersionNotAvailable::class => new ProblemType('api-version-not-available', 'API version not available'),
            ApiVersionNotSupported::class => new ProblemType('api-version-not-supported', 'API version not supported'),
            IdempotencyKeyReused::class => new ProblemType('idempotency-key-reused', 'Idempotency key reused'),
            IdempotencyKeyUnusable::class => new ProblemType('idempotency-key-unusable', 'Idempotency key unusable'),
            IdempotencyStoreUnavailable::class => new ProblemType('idempotency-store-unavailable', 'Idempotency store unavailable'),
            RateLimitExceeded::class => new ProblemType('rate-limit-exceeded', 'Rate limit exceeded'),
            RequestAlreadyInFlight::class => new ProblemType('request-already-in-flight', 'Request already in flight'),
            RequestBodyUnreadable::class => new ProblemType('request-body-unreadable', 'Request body unreadable'),
            RequestFieldInvalid::class => new ProblemType('request-field-invalid', 'Request field invalid'),
            RequestHasSeveralProblems::class => new ProblemType('request-has-several-problems', 'Request has several problems'),
            RequestMediaTypeNotSupported::class => new ProblemType('request-media-type-not-supported', 'Request media type not supported'),
        ];
    }
}
