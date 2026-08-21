<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Write;

use Ajajaj\Api\Exception\InvalidRequestField;
use Ajajaj\Api\MergePatch\MergePatchDocument;
use Ajajaj\Api\MergePatch\PatchedValues;
use Ajajaj\Api\Problem\MultipleProblems;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Ajajaj\Api\Problem\ViolationProblems;
use Ajajaj\Catalogue\Code\ProductFactory;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Exception\InvalidCurrency;
use Psr\Clock\ClockInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * RFC 7386 semantics over a product: omitted preserves, `null` clears, anything else sets.
 */
final readonly class MergePatchProductWriter implements ProductWriter
{
    /**
     * Every member a patch may name. An unknown one is refused rather than ignored, for the
     * same reason an unknown query parameter is: `{"desciption": "…"}` accepted quietly
     * returns 200 having changed nothing, and the client believes it saved.
     */
    private const array WRITABLE_MEMBERS = ['code', 'price', 'currency', 'available', 'translations'];

    private const array WRITABLE_TRANSLATION_MEMBERS = ['name', 'slug', 'description'];

    public function __construct(
        private ProductFactory $productFactory,
        private ValidatorInterface $validator,
        private ViolationProblems $violationProblems,
        private ClockInterface $clock,
        private string $defaultCurrency,
    ) {}

    public function create(ProductWrite $write): Product
    {
        $values = new PatchedValues('');
        $problems = $this->unknownMembers($write);

        // Required on create, and only on create: a patch of an existing product may leave
        // the price alone, but a product cannot come into existence without one. Reported as
        // a missing field rather than defaulted, because no number here would be right.
        if (!$write->namesPrice()) {
            $problems[] = new InvalidRequestField('/price', null, 'price is required when creating a product.');
        }

        $amount = $write->namesPrice() ? $values->integer('price', $write->price()) : null;
        $currency = $this->currencyFrom($write, $values);
        $code = $write->namesCode() ? $values->string('code', $write->code()) : null;

        $problems = [...$problems, ...$values->problems()];

        if ($problems !== []) {
            throw $this->asOneProblem($problems);
        }

        if ($amount === null || $currency === null) {
            throw new \LogicException('A value that failed to read must have been reported as a problem.');
        }

        $product = $this->productFactory->create(new Money($amount, $currency), $code);

        if ($write->namesAvailable()) {
            $this->applyAvailability($write, $product, $values);
        }

        $this->applyTranslations($write, $product, $values);

        if ($values->problems() !== []) {
            throw $this->asOneProblem($values->problems());
        }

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
            $problems[] = new InvalidRequestField(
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

        $amount = $values->integer('price', $write->price());
        $currency = $write->namesCurrency()
            ? $values->string('currency', $write->currency())
            : $currentPrice->currency;

        if ($amount === null || $currency === null) {
            return;
        }

        try {
            $variant->setPrice(new Money($amount, $currency));
        } catch (InvalidCurrency $invalid) {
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
     * Each named locale is patched independently, and a locale sent as `null` is removed.
     *
     * The nesting is what makes that possible: patching `cs` must leave `pl` alone, which is
     * merge-patch applied one level down rather than a special case.
     */
    private function applyTranslations(ProductWrite $write, Product $product, PatchedValues $values): void
    {
        foreach ($write->translatedLocales() as $locale) {
            if ($write->clearsTranslation($locale)) {
                $this->removeTranslation($product, $locale);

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

        foreach ($patch->namedMembers() as $member) {
            if (!\in_array($member, self::WRITABLE_TRANSLATION_MEMBERS, true)) {
                $localeValues->refuseMember($member, $patch->value($member), \sprintf(
                    'A translation has no member "%s". Known members: %s.',
                    $member,
                    \implode(', ', self::WRITABLE_TRANSLATION_MEMBERS),
                ));
            }
        }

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
                $problems[] = new InvalidRequestField('/' . $member, null, \sprintf(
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
        return \count($problems) === 1 ? $problems[0] : new MultipleProblems($problems);
    }
}
