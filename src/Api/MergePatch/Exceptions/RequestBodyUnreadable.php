<?php

declare(strict_types=1);

namespace Ajajaj\Api\MergePatch\Exceptions;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * The request body could not be read at all — absent, not JSON, or JSON that is not an object.
 *
 * 400 rather than the 422 a failing *field* gets, and the distinction is the client's remedy:
 * this one has to fix how it serialises, that one has to fix a value. Publishing both as one
 * status would leave a client unable to tell "my JSON is broken" from "my slug is".
 *
 * The malformed body is never echoed back. It may be enormous, it may be binary, and it is by
 * definition not parseable — so `given` names the location and nothing else, and the prose
 * says what was wrong with it.
 */
class RequestBodyUnreadable extends BadRequestHttpException implements ProvidesApiProblem
{
    /**
     * Exists only to make `$message` required, where the parent defaults it to `''`. The
     * prose promised above is that message, so a caller must have one to raise this at all.
     */
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'request-body-unreadable',
            title: 'Request body unreadable',
            status: $this->getStatusCode(),
            // The empty JSON Pointer, which RFC 6901 defines as addressing the whole document.
            // The same member a field failure uses, so a client reads one addressing scheme
            // whether the whole body or one member of it was refused.
            metadata: ProblemMetadata::forPointer(''),
        );
    }
}
