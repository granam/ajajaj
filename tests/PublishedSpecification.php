<?php

declare(strict_types=1);

namespace Ajajaj\Tests;

use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates a real response field by field against the OpenAPI document the API itself serves,
 * so a test cannot pass against a stale copy of the spec.
 */
readonly class PublishedSpecification
{
    public static function assertResponseMatches(
        TestCase $test,
        KernelBrowser $client,
        string $method,
        string $path,
        Response $response,
    ): void {
        // Converted *before* the spec is fetched: fetching it is another request through the
        // same client, which replaces its current response, and the spec would then be
        // validated against the product schema and fail for the wrong reason.
        $psrResponse = new PsrHttpFactory()->createResponse($response);

        $client->request('GET', '/openapi.json');

        $validator = new ValidatorBuilder()
            ->fromJson(ResponseBody::of($client->getResponse()))
            ->getResponseValidator();

        // The library reports "body does not match schema" and puts which field, and how, in
        // the cause chain; unwrapping it is what makes the failure fixable.
        try {
            $validator->validate(new OperationAddress($path, $method), $psrResponse);
        } catch (\Throwable $mismatch) {
            $reasons = [];

            for ($cause = $mismatch; $cause !== null; $cause = $cause->getPrevious()) {
                $reasons[] = $cause->getMessage();
            }

            Assert::fail(\sprintf(
                "%s %s does not match its published schema:\n  %s\n\nResponse body:\n%s",
                \strtoupper($method),
                $path,
                \implode("\n  ", $reasons),
                ResponseBody::of($response),
            ));
        }

        // The validator reports a mismatch by throwing, so reaching this line is the pass;
        // counted, because a test asserting nothing is reported as risky.
        $test->addToAssertionCount(1);
    }
}
