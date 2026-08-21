<?php

declare(strict_types=1);

namespace Ajajaj\Api\MergePatch;

use Ajajaj\Api\Exception\InvalidRequestField;
use Ajajaj\Api\Problem\ProvidesApiProblem;

/**
 * Reads a member of a patch as the type an endpoint needs, collecting the failure rather
 * than throwing it.
 *
 * Collected, because a body wrong in three places must report three problems: a client that
 * hears about one field per round trip fixes them one at a time, which is the same failure
 * `criteriaFrom()` was rewritten to stop doing for query parameters. So each reader records a
 * problem and returns null, and the caller decides when the set is complete.
 *
 * The type check has to happen before the entity is touched at all. `$variant->setPrice()`
 * takes a Money whose amount is an int, so handing it a string is a TypeError — a 500 blaming
 * the server for a request it should have refused with a 422 naming the field.
 *
 * Not readonly: it accumulates. The collected problems are read back through {@see problems()}
 * rather than through a reference parameter, so a caller cannot lose them by rebinding its own
 * variable.
 */
final class PatchedValues
{
    /** @var list<ProvidesApiProblem&\Throwable> */
    private array $problems = [];

    public function __construct(
        private readonly string $pointerPrefix,
    ) {}

    public function string(string $member, mixed $value): ?string
    {
        if (\is_string($value)) {
            return $value;
        }

        $this->refuse($member, $value, 'a string');

        return null;
    }

    /**
     * An integer, and deliberately not an integer-shaped string.
     *
     * `"price": "47000"` is refused rather than coerced, because a client sending a string
     * where the schema publishes an integer has a bug this is the cheapest place to find. A
     * float is refused for the same reason and one more: money is minor units, so `470.5`
     * names a fraction of a haléř that no amount can hold.
     */
    public function integer(string $member, mixed $value): ?int
    {
        if (\is_int($value)) {
            return $value;
        }

        $this->refuse($member, $value, 'an integer');

        return null;
    }

    /**
     * An integer that is zero or more, for a member where a negative number is meaningless.
     *
     * A price is the case: it enters as minor units from a client, and nothing downstream
     * refuses a negative one — `Money` validates its currency and not its amount, deliberately,
     * because a later refund or adjustment is a signed amount over the same value object. So
     * the sign is checked where the *meaning* is known, which is the member being read.
     */
    public function unsignedInteger(string $member, mixed $value): ?int
    {
        $integer = $this->integer($member, $value);

        if ($integer === null) {
            return null;
        }

        if ($integer < 0) {
            $this->refuseMember($member, $value, \sprintf('%s cannot be negative, got %d.', $member, $integer));

            return null;
        }

        return $integer;
    }

    public function boolean(string $member, mixed $value): ?bool
    {
        if (\is_bool($value)) {
            return $value;
        }

        $this->refuse($member, $value, 'a boolean');

        return null;
    }

    /**
     * A string, or null when the client asked to clear the member.
     *
     * The one reader that accepts null, because it serves a nullable column: clearing a
     * description is meaningful, and merge-patch spells that `null`. A member with no
     * nullable column behind it uses string() instead, so "clear this" is refused where it
     * cannot be honoured rather than silently ignored.
     */
    public function nullableString(string $member, mixed $value): ?string
    {
        if ($value === null || \is_string($value)) {
            return $value;
        }

        $this->refuse($member, $value, 'a string or null');

        return null;
    }

    /**
     * Records a failure this class could not have detected — a value that read as the right
     * type and was still wrong, such as a currency code the shop does not price in.
     */
    public function refuseMember(string $member, mixed $value, string $message): void
    {
        $this->problems[] = new InvalidRequestField(
            pointer: $this->pointerPrefix . '/' . $member,
            value: $value,
            message: $message,
        );
    }

    /**
     * Takes over a problem found further down — a member of a nested patch, which is read
     * under its own pointer prefix and must still reach the one set the caller throws.
     */
    public function addProblem(ProvidesApiProblem&\Throwable $problem): void
    {
        $this->problems[] = $problem;
    }

    /**
     * @return list<ProvidesApiProblem&\Throwable>
     */
    public function problems(): array
    {
        return $this->problems;
    }

    private function refuse(string $member, mixed $value, string $expected): void
    {
        $this->refuseMember(
            $member,
            $value,
            \sprintf('%s must be %s, got %s.', $member, $expected, \get_debug_type($value)),
        );
    }
}
