<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Write;

use Ajajaj\Api\MergePatch\MergePatchDocument;
use Ajajaj\Api\MergePatch\PatchedValues;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Ajajaj\Api\Problem\ViolationProblems;
use Ajajaj\Catalogue\Code\ProductFactory;
use Ajajaj\Catalogue\Entity\Exceptions\CurrencyInvalid;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Exceptions\RequestFieldInvalid;
use Ajajaj\Exceptions\RequestHasSeveralProblems;
use Psr\Clock\ClockInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * RFC 7386 semantics over a product: omitted preserves, `null` clears, anything else sets.
 * Creating and replacing read the body as a whole product instead, through one reader.
 */
readonly class MergePatchProductWriter implements ProductWriter
{
    /**
     * Every member a patch may name. An unknown one is refused rather than ignored, for the
     * same reason an unknown query parameter is: `{"desciption": "…"}` accepted quietly
     * returns 200 having changed nothing, and the client believes it saved.
     */
    private const array WRITABLE_MEMBERS = ['code', 'price', 'currency', 'available', 'translations'];

    private const array WRITABLE_TRANSLATION_MEMBERS = ['name', 'slug', 'description'];

    /**
     * The shape of a BCP 47 tag, checked only far enough to know it is one: letters, then
     * optional subtags. Whether the locale *exists* is the translation resolver's question and
     * is answered against the Locale table, not here.
     *
     * It has to be checked at all because a key that looks like a number stops being a string.
     * PHP coerces `'1'` to `int` when it becomes an array key, so carrying a locale through one
     * turned it into an integer and `Product::translate(string $locale, …)` threw a TypeError
     * under strict_types — a 500 for a request that deserved a 422. Refusing the shape removes
     * the class rather than patching the symptom, since a numeric locale was never meaningful.
     */
    private const string LANGUAGE_TAG_PATTERN = '/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/';

    public function __construct(
        private ProductFactory $productFactory,
        private ValidatorInterface $validator,
        private ViolationProblems $violationProblems,
        private ClockInterface $clock,
        private string $defaultCurrency,
        private string $defaultLocale,
    ) {}

    public function create(ProductWrite $write): Product
    {
        // Read whole before the factory is asked for a product, because that draws from a
        // PostgreSQL sequence: nextval() is deliberately not rolled back, so a client retrying a
        // refused create would burn a code on every attempt and leave permanent gaps in the series.
        $whole = $this->wholeProduct($write, null);

        $product = $this->productFactory->create(new Money($whole['amount'], $whole['currency']), $whole['code']);

        if ($whole['available'] !== null) {
            $product->getDefaultVariant()->setAvailable($whole['available']);
        }

        $this->translateAll($product, $whole['translations']);

        return $this->validated($product);
    }

    public function replace(ProductWrite $write, Product $product): Product
    {
        $whole = $this->wholeProduct($write, $product);
        $variant = $product->getDefaultVariant();

        $variant->setPrice(new Money($whole['amount'], $whole['currency']));
        $variant->setAvailable($whole['available'] ?? ProductVariant::AVAILABLE_BY_DEFAULT);

        foreach ($product->getTranslations()->getKeys() as $locale) {
            if (!isset($whole['translations'][$locale])) {
                $this->removeTranslation($product, (string) $locale);
            }
        }

        $this->translateAll($product, $whole['translations']);

        return $this->validated($product);
    }

    public function apply(ProductWrite $write, Product $product): Product
    {
        $values = new PatchedValues('');
        $problems = $this->unknownMembers($write);

        // The code is the key an import matches on and the address this product answers at.
        // Changing it through the same request that changes everything else would silently
        // move the resource the client is patching — so it is refused here and will be its
        // own operation if it is ever wanted. Refused rather than ignored: a client that
        // asked to rename must not get a 200 that renamed nothing.
        if ($write->namesCode()) {
            $problems[] = new RequestFieldInvalid(
                '/code',
                $write->code(),
                'A product code cannot be changed; it is the identifier this product is addressed by.',
            );
        }

        if ($write->namesPrice() || $write->namesCurrency()) {
            $this->applyPrice($write, $product, $values);
        }

        if ($write->namesAvailable()) {
            $this->applyAvailability($write, $product, $values);
        }

        $this->applyTranslations($write, $product, $values);

        $problems = [...$problems, ...$values->problems()];

        if ($problems !== []) {
            throw $this->asOneProblem($problems);
        }

        return $this->validated($product);
    }

    /**
     * A body that is the whole product, read for create() or, given the product, replace().
     *
     * Everything is checked before anything is thrown, so one bad body reports all that is
     * wrong with it in one round trip rather than one field per retry.
     *
     * @return array{
     *     amount: int,
     *     currency: string,
     *     code: string|null,
     *     available: bool|null,
     *     translations: array<string, array{name: string, slug: string, description: string|null}>,
     * }
     *
     * @throws \Throwable&ProvidesApiProblem
     */
    private function wholeProduct(ProductWrite $write, ?Product $replaced): array
    {
        $values = new PatchedValues('');
        $problems = $this->unknownMembers($write);

        // No number would be right as a default, so it is reported missing rather than invented.
        if (!$write->namesPrice()) {
            $problems[] = new RequestFieldInvalid(
                '/price',
                null,
                $replaced === null ? 'price is required when creating a product.' : 'price is required when replacing a product.',
            );
        }

        $amount = $write->namesPrice() ? $values->unsignedInteger('price', $write->price()) : null;
        $currency = $this->currencyFrom($write, $values);
        $code = $write->namesCode() ? $values->string('code', $write->code()) : null;
        $available = $write->namesAvailable() ? $values->boolean('available', $write->available()) : null;

        // The code is the address this product answers at; a body naming another would move it.
        if ($replaced !== null && $code !== null && $code !== $replaced->getCode()) {
            $values->refuseMember(
                'code',
                $code,
                \sprintf('A product code cannot be changed; this product is addressed by "%s".', $replaced->getCode()),
            );
        }

        $translations = $this->readTranslations($write, $values, $replaced !== null);

        // The read path walks requested -> parent -> default and throws when none answers, so a
        // product without the shop's own locale 500s every GET of it, and the whole listing.
        if (!isset($translations[$this->defaultLocale])) {
            $values->refuseMember(
                'translations',
                null,
                \sprintf(
                    'A product needs a translation in "%s", the shop locale; without it the '
                    . 'product cannot be displayed in any locale.',
                    $this->defaultLocale,
                ),
            );
        }

        $problems = [...$problems, ...$values->problems()];

        if ($problems !== []) {
            throw $this->asOneProblem($problems);
        }

        if ($amount === null || $currency === null) {
            throw new \LogicException('A value that failed to read must have been reported as a problem.');
        }

        return [
            'amount' => $amount,
            'currency' => $currency,
            'code' => $code,
            'available' => $available,
            'translations' => $translations,
        ];
    }

    /**
     * @param array<string, array{name: string, slug: string, description: string|null}> $translations
     */
    private function translateAll(Product $product, array $translations): void
    {
        foreach ($translations as $locale => $translation) {
            $product->translate(
                $locale,
                $translation['name'],
                $translation['slug'],
                $translation['description'],
                $this->clock->now(),
            );
        }
    }

    /**
     * Price and currency travel together, because a Money is one value.
     *
     * Naming only `price` keeps the currency the variant already holds, which is what
     * "change the price" means. Naming only `currency` is refused: it would reinterpret the
     * existing amount as a different currency — 47000 CZK silently becoming 47000 EUR — and
     * no client can mean that.
     */
    private function applyPrice(ProductWrite $write, Product $product, PatchedValues $values): void
    {
        $variant = $product->getDefaultVariant();
        $currentPrice = $variant->getPrice();

        if (!$write->namesPrice()) {
            $values->refuseMember(
                'currency',
                $write->currency(),
                'currency cannot be changed on its own; send price alongside it, '
                . 'or the existing amount would be reinterpreted in another currency.',
            );

            return;
        }

        $amount = $values->unsignedInteger('price', $write->price());
        $currency = $write->namesCurrency()
            ? $values->string('currency', $write->currency())
            : $currentPrice->currency;

        if ($amount === null || $currency === null) {
            return;
        }

        try {
            $variant->setPrice(new Money($amount, $currency));
        } catch (CurrencyInvalid $invalid) {
            // Money refuses a malformed code by throwing, which outside a write path is a
            // programming error and is left to fail loudly. Here the value came from a client,
            // so it is a 422 naming the field rather than a 500 naming us.
            $values->refuseMember('currency', $currency, $invalid->getMessage());
        }
    }

    private function applyAvailability(ProductWrite $write, Product $product, PatchedValues $values): void
    {
        $available = $values->boolean('available', $write->available());

        if ($available !== null) {
            $product->getDefaultVariant()->setAvailable($available);
        }
    }

    /**
     * A whole product's translations, read and checked without touching any product.
     *
     * Separate from applyTranslations() because a whole product has nothing to merge into:
     * every value comes from the body, so reading them needs no entity — which is what lets
     * the whole body be validated before the factory draws a code from the sequence.
     *
     * A locale sent as `null` is refused rather than treated as a removal: a created product
     * has nothing to remove, a replaced one loses every locale the body leaves out, and either
     * way accepting it would answer success for a locale the client believes it supplied.
     *
     * @return array<string, array{name: string, slug: string, description: string|null}>
     */
    private function readTranslations(ProductWrite $write, PatchedValues $values, bool $replacing): array
    {
        if ($write->namesTranslations() && !$write->namesTranslationObject()) {
            $this->refuseTranslationsShape($write, $values, $replacing);

            return [];
        }

        $translations = [];

        foreach ($write->translatedLocales() as $locale) {
            if (!$this->isLanguageTag($locale)) {
                $this->refuseLocale($locale, $values);

                continue;
            }

            $pointer = '/translations/' . $locale;

            if ($write->clearsTranslation($locale)) {
                $values->refuseMember(
                    'translations/' . $locale,
                    null,
                    $replacing
                        ? \sprintf('A replacement lists the translations to keep; leave "%s" out to remove it.', $locale)
                        : \sprintf('There is no translation for "%s" to remove on a product being created.', $locale),
                );

                continue;
            }

            if (!$write->namesTranslationObjectFor($locale)) {
                $this->refuseTranslationShape($write, $locale, $values, $replacing);

                continue;
            }

            $patch = $write->translation($locale);
            $localeValues = new PatchedValues($pointer);

            $this->refuseUnknownTranslationMembers($patch, $localeValues);

            // Absent means the empty string here, which the entity's NotBlank then refuses by
            // pointer — a caller creating a translation without a name has to be told which
            // field is missing, and the constraint beside the column is what knows.
            $name = $patch->names('name') ? $localeValues->string('name', $patch->value('name')) : '';
            $slug = $patch->names('slug') ? $localeValues->string('slug', $patch->value('slug')) : '';
            $description = $patch->names('description')
                ? $localeValues->nullableString('description', $patch->value('description'))
                : null;

            foreach ($localeValues->problems() as $problem) {
                $values->addProblem($problem);
            }

            if ($localeValues->problems() !== []) {
                continue;
            }

            // Stated as a guard rather than defaulted, matching applyTranslation(): a null
            // here means string() failed without recording a problem, which is a bug in this
            // class. Substituting '' would hide it and store a blank name instead.
            if ($name === null || $slug === null) {
                throw new \LogicException('A value that failed to read must have been reported as a problem.');
            }

            $translations[$locale] = ['name' => $name, 'slug' => $slug, 'description' => $description];
        }

        return $translations;
    }

    /**
     * Each named locale is patched independently, and a locale sent as `null` is removed.
     *
     * The nesting is what makes that possible: patching `cs` must leave `pl` alone, which is
     * merge-patch applied one level down rather than a special case.
     */
    private function applyTranslations(ProductWrite $write, Product $product, PatchedValues $values): void
    {
        // A `translations` that is not an object names no locales, so the loop below would do
        // nothing and answer 200 — a client asking to remove every translation, or sending an
        // array by mistake, would be told it succeeded. Refused instead, for the same reason
        // an unknown member is: silence is the one answer a write must never give.
        //
        // Including `"translations": null`. Merge-patch would read it as "remove them all",
        // which is a real request and one this endpoint does not implement; answering it with
        // a 200 that kept every translation would be worse than refusing it. Locales are
        // removed one at a time, `{"translations": {"pl": null}}`.
        if ($write->namesTranslations() && !$write->namesTranslationObject()) {
            $this->refuseTranslationsShape($write, $values);

            return;
        }

        foreach ($write->translatedLocales() as $locale) {
            if (!$this->isLanguageTag($locale)) {
                $this->refuseLocale($locale, $values);

                continue;
            }

            if ($write->clearsTranslation($locale)) {
                // The shop's own locale cannot be removed, for the same reason a create must
                // supply it: the read path walks requested -> parent -> default and treats
                // "none answered" as unrecoverable. Removing it left a product no GET could
                // render — and because the listing renders every product, one such row 500'd
                // the whole collection endpoint rather than just its own page.
                if ($locale === $this->defaultLocale) {
                    $values->refuseMember(
                        'translations/' . $locale,
                        null,
                        \sprintf(
                            'The translation in "%s", the shop locale, cannot be removed; without '
                            . 'it the product cannot be displayed in any locale.',
                            $locale,
                        ),
                    );

                    continue;
                }

                $this->removeTranslation($product, $locale);

                continue;
            }

            // The same silent no-op one level down: a locale holding a string or a list names
            // no members, so applying it would change nothing and answer 200. Caught here
            // rather than inside applyTranslation(), which reads members and cannot tell "this
            // patch names none" from "this value was never a patch".
            if (!$write->namesTranslationObjectFor($locale)) {
                $this->refuseTranslationShape($write, $locale, $values);

                continue;
            }

            $this->applyTranslation($write->translation($locale), $product, $locale, $values);
        }
    }

    private function applyTranslation(
        MergePatchDocument $patch,
        Product $product,
        string $locale,
        PatchedValues $values,
    ): void {
        $pointer = '/translations/' . $locale;
        $localeValues = new PatchedValues($pointer);
        $existing = $product->getTranslation($locale);

        $this->refuseUnknownTranslationMembers($patch, $localeValues);

        // Absent on an existing translation means "leave it"; absent on a new one means the
        // empty string, which the entity's NotBlank then refuses by pointer. That is the
        // intended path — a caller creating a translation without a name has to be told
        // which field is missing, and the constraint beside the column is what knows.
        $name = $patch->names('name')
            ? $localeValues->string('name', $patch->value('name'))
            : $existing?->getName() ?? '';

        $slug = $patch->names('slug')
            ? $localeValues->string('slug', $patch->value('slug'))
            : $existing?->getSlug() ?? '';

        $description = $patch->names('description')
            ? $localeValues->nullableString('description', $patch->value('description'))
            : $existing?->getDescription();

        foreach ($localeValues->problems() as $problem) {
            $values->addProblem($problem);
        }

        if ($localeValues->problems() !== []) {
            return;
        }

        if ($name === null || $slug === null) {
            throw new \LogicException('A value that failed to read must have been reported as a problem.');
        }

        $product->translate($locale, $name, $slug, $description, $this->clock->now());
    }

    /**
     * A `translations` that is not an object names no locales, so applying it would change
     * nothing and answer success — a client asking to remove every translation, or sending an
     * array by mistake, would be told it worked. Silence is the one answer a write must never
     * give.
     *
     * `"translations": null` is included deliberately. Merge-patch reads it as "remove them
     * all", which is a real request this endpoint does not implement, and answering it with a
     * 200 that kept every translation would be worse than refusing it. Locales are removed one
     * at a time, `{"translations": {"pl": null}}`.
     */
    private function refuseTranslationsShape(ProductWrite $write, PatchedValues $values, bool $replacing = false): void
    {
        $values->refuseMember(
            'translations',
            $write->translations(),
            $replacing
                ? 'translations must be an object keyed by locale, holding every translation the product keeps.'
                : 'translations must be an object keyed by locale; remove a single locale with '
                    . '{"translations": {"<locale>": null}}.',
        );
    }

    /**
     * The same silence one level down: a locale holding a string or a list names no members,
     * so reading it would apply nothing and report success.
     */
    private function refuseTranslationShape(
        ProductWrite $write,
        string $locale,
        PatchedValues $values,
        bool $replacing = false,
    ): void {
        $values->refuseMember(
            'translations/' . $locale,
            $write->translationValue($locale),
            \sprintf(
                $replacing
                    ? 'The translation for "%s" must be an object of name, slug and description; '
                        . 'leave the locale out to remove it.'
                    : 'The translation for "%s" must be an object of name, slug and description, '
                        . 'or null to remove it.',
                $locale,
            ),
        );
    }

    private function isLanguageTag(string $locale): bool
    {
        return \preg_match(self::LANGUAGE_TAG_PATTERN, $locale) === 1;
    }

    /**
     * `given.value` is null here rather than the object the client sent, and deliberately: what
     * was refused is the *key*, which the pointer already names. Echoing the translation beside
     * it would show a perfectly good object next to a message saying it was rejected.
     */
    private function refuseLocale(string $locale, PatchedValues $values): void
    {
        $values->refuseMember(
            'translations/' . $locale,
            null,
            \sprintf('"%s" is not a language tag; translations are keyed by BCP 47 locale, e.g. cs or de-AT.', $locale),
        );
    }

    private function refuseUnknownTranslationMembers(MergePatchDocument $patch, PatchedValues $values): void
    {
        foreach ($patch->namedMembers() as $member) {
            if (!\in_array($member, self::WRITABLE_TRANSLATION_MEMBERS, true)) {
                $values->refuseMember($member, $patch->value($member), \sprintf(
                    'A translation has no member "%s". Known members: %s.',
                    $member,
                    \implode(', ', self::WRITABLE_TRANSLATION_MEMBERS),
                ));
            }
        }
    }

    private function removeTranslation(Product $product, string $locale): void
    {
        $translation = $product->getTranslation($locale);

        if ($translation !== null) {
            // orphanRemoval on the mapping turns the detachment into a DELETE. Removing a
            // locale nobody translated is not an error: merge-patch defines removal of an
            // absent member as a no-op, and refusing it would make a retried request fail.
            $product->getTranslations()->remove($locale);
        }
    }

    private function currencyFrom(ProductWrite $write, PatchedValues $values): ?string
    {
        if (!$write->namesCurrency()) {
            return $this->defaultCurrency;
        }

        $currency = $values->string('currency', $write->currency());

        if ($currency === null) {
            return null;
        }

        if (\preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            $values->refuseMember(
                'currency',
                $currency,
                \sprintf('Expected a 3-letter upper-case ISO 4217 code, got "%s".', $currency),
            );

            return null;
        }

        return $currency;
    }

    /**
     * @return list<ProvidesApiProblem&\Throwable>
     */
    private function unknownMembers(ProductWrite $write): array
    {
        $problems = [];

        foreach ($write->namedMembers() as $member) {
            if (!\in_array($member, self::WRITABLE_MEMBERS, true)) {
                // The value the client sent, not null: `given.value` means "what you sent" on
                // every problem type, and publishing null for a member the client demonstrably
                // populated contradicts that — which is most confusing exactly where this error
                // fires, when someone is looking at a typo'd field name wondering what reached
                // the server.
                $problems[] = new RequestFieldInvalid('/' . $member, $write->value($member), \sprintf(
                    'A product has no member "%s". Known members: %s.',
                    $member,
                    \implode(', ', self::WRITABLE_MEMBERS),
                ));
            }
        }

        return $problems;
    }

    /**
     * The entity's own constraints have the last word, and they are where the rules live —
     * the code pattern, the slug shape, the uniqueness of both. Validating here rather than
     * duplicating them onto a DTO is what keeps one definition of a valid product for the
     * API, the fixtures and the eventual import.
     */
    private function validated(Product $product): Product
    {
        $violations = $this->validator->validate($product);

        if (\count($violations) > 0) {
            throw $this->violationProblems->fromViolations($violations);
        }

        return $product;
    }

    /**
     * @param non-empty-list<ProvidesApiProblem&\Throwable> $problems
     */
    private function asOneProblem(array $problems): \Throwable&ProvidesApiProblem
    {
        // One failure stays one problem, the rule this API applies everywhere: wrapping the
        // common case would make every client unwrap a single-element array forever.
        return \count($problems) === 1 ? $problems[0] : new RequestHasSeveralProblems($problems);
    }
}
