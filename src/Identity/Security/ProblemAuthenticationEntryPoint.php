<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Security;

use Ajajaj\Identity\Api\Exception\AuthenticationRequired;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * What answers a request that needed a credential and had none.
 *
 * Without it Symfony's default answers a bare 401 with an empty body and an HTML content
 * type — which fails the published Problem schema, so ApiMatchesDocumentationTest catches it,
 * and would tell a client parsing JSON nothing at all.
 *
 * Throwing rather than returning a Response keeps the body coming from the single renderer
 * every other error uses. One error shape in this API, including this one.
 */
final readonly class ProblemAuthenticationEntryPoint implements AuthenticationEntryPointInterface
{
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        throw new AuthenticationRequired(previous: $authException);
    }
}
