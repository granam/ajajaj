<?php

declare(strict_types=1);

namespace Ajajaj\Worker;

/**
 * A shared service that keeps mutable state deliberately, and is not resettable.
 *
 * Only for state that is a fact about the *build* rather than about a request — a lookup
 * memoised from the compiled container always answers the same for the same input, so it
 * cannot carry one request's data into the next. State read from the database is the
 * opposite case and belongs behind `ResetInterface`.
 *
 * Carrying this attribute is a claim that has to be argued at the class, so
 * `StatelessResidentServicesPass` requires a reason and prints it back when it refuses
 * something else. Whoever adds the second one should be made to write the sentence.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class StatelessService
{
    public function __construct(
        public string $because,
    ) {}
}
