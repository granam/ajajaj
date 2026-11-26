<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\Api\MergePatch\Exceptions\RequestBodyUnreadable;

/**
 * What a `request-body-unreadable` body carries beyond the standard members.
 *
 * Core rather than a module's, for the same reason as the version and format types: whether
 * a request body is readable at all is HTTP's question, not any domain's.
 */
readonly class RequestBodyUnreadableDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return RequestBodyUnreadable::class;
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'The request body could not be read: it was empty, was not valid JSON, or was '
            . 'JSON that is not an object. Distinct from `request-field-invalid`, which means '
            . 'the body parsed and was understood and one of its values broke a rule — the '
            . 'remedies differ, so the statuses do: this is 400, that is 422. The malformed '
            . 'body is never echoed back, so `given` names only the location (the empty '
            . 'pointer, addressing the whole body) and the prose says what was wrong.';
    }
}
