<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Api\Problem;

use Ajajaj\Api\Problem\DocumentsProblemType;

/**
 * What an `authentication-required` body carries beyond the standard members.
 *
 * Its metadata is entirely core vocabulary — `given.header`, already described by
 * ProblemSchema — so this publishes no members of its own. It exists for the description:
 * a client's whole decision is whether retrying can help, and the two auth problems differ on
 * exactly that.
 */
final readonly class AuthenticationRequiredDocumentation implements DocumentsProblemType
{
    public function typeSlug(): string
    {
        return 'authentication-required';
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'The request carried no usable credential — none was sent, it was malformed, or '
            . 'it identifies nobody. Send one in the Authorization header and retry. Distinct '
            . 'from permission-denied, where a valid credential simply does not entitle its '
            . 'holder to the operation.';
    }
}
