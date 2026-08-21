<?php

declare(strict_types=1);

namespace Ajajaj\Api\MergePatch;

/**
 * A decoded JSON Merge Patch body, which answers the one question a plain DTO cannot.
 *
 * RFC 7386 gives three states where a nullable property gives two:
 *
 *     member omitted            leave the target alone          absent
 *     "description": null       remove the member               explicit clear
 *     "description": ""         set it to the empty string      empty, an ordinary value
 *
 * That is the import contract from docs/priorities.md — an omitted column preserves, a
 * present-but-empty column clears — already standardised, with a media type of its own.
 *
 * Why this class exists at all: decode a body into a DTO with `?string $description` and the
 * first two states become the same `null`, so "leave it alone" and "clear it" are
 * indistinguishable *after* decoding and the three-state rule is lost before any code can
 * apply it. The distinction only survives while the decoded array is still an array, which
 * is what this holds.
 *
 * Deliberately not recursive. Merge Patch is defined recursively, and a nested patch is
 * meaningful for `translations`, where each locale is patched independently — so nesting is
 * read one level down through {@see patchAt()} rather than applied wholesale. Applying it
 * generically would need a target document to merge into, and this API's targets are
 * entities, not JSON.
 */
final readonly class MergePatchDocument
{
    /**
     * @param array<string, mixed> $members the decoded body, exactly as it arrived
     */
    public function __construct(
        private array $members = [],
    ) {}

    /**
     * Whether the client named this member at all — the `absent` / present distinction, and
     * the one a nullable DTO property cannot make.
     */
    public function names(string $member): bool
    {
        return \array_key_exists($member, $this->members);
    }

    /**
     * Whether the client asked for this member to be removed: present, and `null`.
     *
     * Asked separately from reading the value, because a caller that wants to distinguish a
     * clear from a set has to branch before it looks at what was sent.
     */
    public function clears(string $member): bool
    {
        return $this->names($member) && $this->members[$member] === null;
    }

    /**
     * What the client sent for this member, or null when it named none.
     *
     * The return type cannot tell a sent `null` from an unnamed member — that is exactly the
     * conflation this class exists to avoid — so a caller which cares must ask {@see names()}
     * or {@see clears()} first. Callers that do not care are the ones for which the two mean
     * the same thing anyway.
     */
    public function value(string $member): mixed
    {
        return $this->members[$member] ?? null;
    }

    /**
     * The nested patch under this member, for a member whose value is itself an object.
     *
     * Returns an empty document when the member is absent or is not an object, so a caller
     * can walk into it unconditionally: an absent branch patches nothing, which is what
     * absence means one level up too.
     */
    public function patchAt(string $member): self
    {
        $nested = $this->value($member);

        return \is_array($nested) ? new self(self::stringKeyed($nested)) : new self();
    }

    /**
     * Every member the client named, in the order it sent them.
     *
     * @return list<string>
     */
    public function namedMembers(): array
    {
        return \array_map(strval(...), \array_keys($this->members));
    }

    /**
     * @param array<mixed> $decoded
     *
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $decoded): array
    {
        $members = [];

        foreach ($decoded as $key => $value) {
            $members[(string) $key] = $value;
        }

        return $members;
    }
}
