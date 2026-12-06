<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\QueryParameter;

use Ajajaj\Api\Problem\ProvidesApiProblem;
use Ajajaj\Api\QueryParameter\OperationName;
use Symfony\Component\HttpFoundation\Request;

/**
 * Refuses query input that PHP's parser discarded before anything here could read it: all but
 * the last value of a repeated key, a parameter nested past `max_input_nesting_level`, a value
 * with no name. An implementation may be switched off, as the default one is in production
 * unless configured otherwise.
 *
 * The parsed query cannot show any of them, so this reads the raw query string. Every other check
 * reads the parsed one, which is why both run.
 */
interface ParsingLosses
{
    /**
     * Problems for input PHP discarded, leaving out what the unknown-name or shape check already
     * reports from the parsed query, so no mistake is reported twice; a parameter they refuse
     * can hide an overwrite until it is fixed.
     *
     * @return list<ProvidesApiProblem&\Throwable>
     */
    public function refuseInputLostInParsing(Request $request, OperationName $operation): array;
}
