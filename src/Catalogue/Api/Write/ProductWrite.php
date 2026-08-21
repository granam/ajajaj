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

    /**
     * Whether `translations` carries an object, which is the only shape it may take.
     *
     * Asked separately from {@see namesTranslations()} because the two failures differ: an
     * absent member is left alone, while a member that is present and the wrong shape has to
     * be refused. Without the distinction a non-object simply names no locales, and the
     * request answers 200 having done nothing.
     */
    public function namesTranslationObject(): bool
    {
        $translations = $this->patch->value('translations');

        // `[]` is accepted, and it is the one case where the list test is misleading:
        // json_decode gives the same empty PHP array for `{}` and `[]`, and `{}` is a
        // perfectly good patch that names no locale and changes nothing. Refusing it would
        // reject a legitimate no-op to catch a mistake nobody makes.
        return \is_array($translations) && ($translations === [] || !\array_is_list($translations));
    }

    public function translations(): mixed
    {
        return $this->patch->value('translations');
    }

    /**
     * Whether one locale's value is an object, which is what a translation patch must be.
     *
     * The same question as {@see namesTranslationObject()} one level down, and needed for the
     * same reason: a locale holding a string names no members, so it would apply nothing and
     * report success.
     */
    public function namesTranslationObjectFor(string $locale): bool
    {
        $translation = $this->translationValue($locale);

        return \is_array($translation) && ($translation === [] || !\array_is_list($translation));
    }

    public function translationValue(string $locale): mixed
    {
        return $this->patch->patchAt('translations')->value($locale);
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
     * What the client sent for any top-level member, named or not.
     *
     * Generic on purpose, unlike the typed readers above: refusing an unknown member has to
     * publish the value that came with it, and by definition there is no accessor for a name
     * this resource does not have.
     */
    public function value(string $member): mixed
    {
        return $this->patch->value($member);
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
