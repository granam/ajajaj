<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Write;

use Ajajaj\Api\MergePatch\MergePatchDocument;

/**
 * What a client asked to change about a product, with `absent` still distinguishable.
 *
 * Not a DTO with nullable properties, and that is the whole point. Decoding a merge patch
 * into `?string $description` collapses "leave it alone" and "clear it" into one `null`
 * before any code can act on the difference — the three-state rule from docs/priorities.md
 * would be lost at the deserializer, silently, with every field looking correct.
 *
 * So the patch document travels intact and this reads it member by member. A caller asks
 * *whether* a member was named before asking what it holds, which is the shape the contract
 * requires and the shape a generated DTO cannot have.
 */
final readonly class ProductWrite
{
    public function __construct(
        private MergePatchDocument $patch,
    ) {}

    public function namesCode(): bool
    {
        return $this->patch->names('code');
    }

    public function code(): mixed
    {
        return $this->patch->value('code');
    }

    public function namesPrice(): bool
    {
        return $this->patch->names('price');
    }

    public function price(): mixed
    {
        return $this->patch->value('price');
    }

    public function namesCurrency(): bool
    {
        return $this->patch->names('currency');
    }

    public function currency(): mixed
    {
        return $this->patch->value('currency');
    }

    public function namesAvailable(): bool
    {
        return $this->patch->names('available');
    }

    public function available(): mixed
    {
        return $this->patch->value('available');
    }

    /**
     * The locales this patch names, each with its own nested patch.
     *
     * Nested rather than flat, because a translation is patched per locale: naming `cs` must
     * leave `pl` untouched, which a flat `name`/`slug` pair could not express at all.
     *
     * @return list<string>
     */
    public function translatedLocales(): array
    {
        return $this->patch->patchAt('translations')->namedMembers();
    }

    public function namesTranslations(): bool
    {
        return $this->patch->names('translations');
    }

    public function translation(string $locale): MergePatchDocument
    {
        return $this->patch->patchAt('translations')->patchAt($locale);
    }

    /**
     * Whether the client asked to remove this locale's translation entirely.
     *
     * `"translations": {"pl": null}` is merge-patch's own spelling of a deletion, one level
     * down. Reading it here rather than in the processor keeps the wire format's meaning in
     * the class that models the wire format.
     */
    public function clearsTranslation(string $locale): bool
    {
        return $this->patch->patchAt('translations')->clears($locale);
    }

    /**
     * Every top-level member the client named, so an unknown one can be refused.
     *
     * @return list<string>
     */
    public function namedMembers(): array
    {
        return $this->patch->namedMembers();
    }
}
