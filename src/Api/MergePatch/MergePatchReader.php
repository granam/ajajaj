<?php

declare(strict_types=1);

namespace Ajajaj\Api\MergePatch;

use Symfony\Component\HttpFoundation\Request;

/**
 * Reads a request body as a JSON Merge Patch document.
 *
 * The seam exists because *what a body is* is the write API's equivalent of the data-source
 * seam: an endpoint asks for a patch and never learns which media type carried it, so
 * accepting a second patch format later (JSON Patch on a sub-resource, per docs/write-api.md)
 * changes an implementation rather than every processor.
 */
interface MergePatchReader
{
    /**
     * @param list<string> $acceptedMediaTypes what this operation takes a body as. Passed in
     *                                         rather than fixed here, because the answer
     *                                         differs per operation: a PATCH takes only
     *                                         merge-patch, since the media type is what tells
     *                                         a client that omission preserves, while a POST
     *                                         creating a whole resource has no such ambiguity
     *                                         and takes plain JSON
     *
     * @throws \Ajajaj\Api\MergePatch\Exceptions\RequestMediaTypeNotSupported when the Content-Type is not
     *                                                           one of them — 415
     * @throws \Ajajaj\Api\MergePatch\Exceptions\RequestBodyUnreadable       when the body is absent, is
     *                                                           not JSON, or is JSON that is
     *                                                           not an object. All three are
     *                                                           400: the endpoint could not
     *                                                           read the request at all,
     *                                                           which is a different failure
     *                                                           from content that broke a rule
     */
    public function read(Request $request, array $acceptedMediaTypes): MergePatchDocument;
}
