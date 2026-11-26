<?php

declare(strict_types=1);

namespace Ajajaj\Api\MergePatch;

use Ajajaj\Api\MergePatch\Exceptions\RequestBodyUnreadable;
use Ajajaj\Api\MergePatch\Exceptions\RequestMediaTypeNotSupported;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reads `application/merge-patch+json`, and plain JSON for a create.
 *
 * The media type is checked here, which it would not have to be if the body were deserialized
 * normally: API Platform's DeserializeListener raises the 415, and `deserialize: false` — set
 * so a typed DTO cannot collapse `absent` and `null` — skips that listener. So the check
 * follows the body to wherever it is now read, rather than being lost with the listener.
 */
readonly class JsonMergePatchReader implements MergePatchReader
{
    public function read(Request $request, array $acceptedMediaTypes): MergePatchDocument
    {
        $this->refuseUnacceptedMediaType($request, $acceptedMediaTypes);

        $body = $request->getContent();

        if (\trim($body) === '') {
            throw new RequestBodyUnreadable('The request body is empty; send a JSON object.');
        }

        try {
            $decoded = \json_decode($body, associative: true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $malformed) {
            throw new RequestBodyUnreadable(
                \sprintf('The request body is not valid JSON: %s.', $malformed->getMessage()),
                $malformed,
            );
        }

        // A JSON array, string or number is valid JSON and is not a patch. RFC 7386 defines a
        // merge patch as an object, and a client sending `[…]` has almost certainly sent the
        // collection it meant to patch one member of.
        //
        // `[]` is the exception, and it has to be stated because the list test cannot see it:
        // json_decode returns the same empty PHP array for `{}` and `[]`, and `{}` is a
        // well-formed patch that names nothing and changes nothing. Refusing it would reject a
        // legal no-op — which a client generating a patch from a diff will send whenever the
        // diff is empty.
        if (!\is_array($decoded) || ($decoded !== [] && \array_is_list($decoded))) {
            throw new RequestBodyUnreadable(\sprintf(
                'The request body must be a JSON object, got %s.',
                \get_debug_type($decoded),
            ));
        }

        $members = [];

        foreach ($decoded as $name => $value) {
            $members[(string) $name] = $value;
        }

        return new MergePatchDocument($members);
    }

    /**
     * Compared on the media type alone, with any parameters dropped: `application/json;
     * charset=utf-8` is the same type as `application/json`, and a client that names a
     * charset must not be refused for it.
     *
     * @param list<string> $acceptedMediaTypes
     */
    private function refuseUnacceptedMediaType(Request $request, array $acceptedMediaTypes): void
    {
        $contentType = (string) $request->headers->get('Content-Type', '');
        $mediaType = \strtolower(\trim(\explode(';', $contentType)[0]));

        if (!\in_array($mediaType, $acceptedMediaTypes, true)) {
            throw new RequestMediaTypeNotSupported($contentType, $acceptedMediaTypes);
        }
    }
}
