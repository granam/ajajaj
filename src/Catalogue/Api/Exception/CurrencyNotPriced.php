<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Exception;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;

/**
 * The shop does not price in the requested currency, and will not convert at a rate.
 *
 * Carries the currency asked for as an extension member. It cannot yet carry the list of
 * available ones — pricing is single-currency, so there is no per-product currency set to
 * publish. Adding `available` later is additive and does not break a client.
 */
final class CurrencyNotPriced extends NotAcceptableHttpException implements ProvidesApiProblem
{
    public function __construct(
        private readonly string $currency,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'currency-not-priced',
            title: 'Currency not priced',
            status: 406,
            metadata: new ProblemMetadata(parameter: 'currency', value: $this->currency),
        );
    }
}
