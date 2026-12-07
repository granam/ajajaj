<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Write;

use Ajajaj\Api\MergePatch\MergePatchReader;
use Ajajaj\Catalogue\Api\Exceptions\ProductNotFound;
use Ajajaj\Catalogue\Api\ProductPresenter;
use Ajajaj\Catalogue\Api\ProductResource;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Translation\RequestedLocale;
use ApiPlatform\Metadata\Operation as OperationMetadata;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Wires POST, PATCH and PUT to the writer, and answers with the product as a reader would see it.
 *
 * It reads the raw request rather than an API Platform-deserialized object, and that is the
 * decision this class exists to hold. Deserializing into a DTO collapses `absent` and
 * `explicit clear` into one null before any code runs, so the three-state contract would be
 * lost at the framework boundary — invisibly, since every field still looks right.
 *
 * @implements ProcessorInterface<mixed, ProductResource>
 */
readonly class ProductWriteProcessor implements ProcessorInterface
{
    private const string MERGE_PATCH = 'application/merge-patch+json';

    /**
     * The vendor type first, matching the response formats: a client that speaks this API's
     * version in Accept can speak it in Content-Type too, rather than having to switch
     * vocabularies between the two halves of one request.
     */
    private const array WHOLE_PRODUCT_MEDIA_TYPES = ['application/vnd.ajajaj.v1+json', 'application/json'];

    public function __construct(
        private MergePatchReader $patchReader,
        private ProductWriter $writer,
        private ProductPresenter $presenter,
        private EntityManagerInterface $entityManager,
        private RequestStack $requestStack,
        private RequestedLocale $requestedLocale,
        private string $defaultCurrency,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function process(
        mixed $data,
        OperationMetadata $operation,
        array $uriVariables = [],
        array $context = [],
    ): ProductResource {
        $request = $this->requestStack->getCurrentRequest();

        if ($request === null) {
            throw new \LogicException('A write operation needs a request to read its body from.');
        }

        // Told apart by name, never by whether the path carries a code: PATCH and PUT both do,
        // and reading one as the other would merge what the client asked to replace.
        $operationName = $operation->getName();

        // A PATCH takes only merge-patch, because there the media type *is* the contract: it
        // tells a client that an omitted member is preserved rather than cleared. POST and PUT
        // both carry a whole product, so that media type would be a lie for them.
        $write = new ProductWrite($this->patchReader->read(
            $request,
            $operationName === ProductResource::PATCH_OPERATION ? [self::MERGE_PATCH] : self::WHOLE_PRODUCT_MEDIA_TYPES,
        ));

        $product = match ($operationName) {
            ProductResource::CREATE_OPERATION => $this->writer->create($write),
            ProductResource::PATCH_OPERATION => $this->writer->apply($write, $this->existing($uriVariables)),
            ProductResource::REPLACE_OPERATION => $this->writer->replace($write, $this->existing($uriVariables)),
            default => throw new \LogicException(\sprintf('Operation "%s" is not a product write.', $operationName)),
        };

        $this->entityManager->persist($product);
        $this->entityManager->flush();

        // Presented through the same presenter the read endpoints use, so a client sees the
        // product it just wrote in exactly the shape a later GET returns. A hand-built
        // response here would be a second definition of a product and would drift.
        return $this->presenter->present(
            $product,
            $this->requestedLocale->of($request),
            $this->defaultCurrency,
        );
    }

    /**
     * @param array<string, mixed> $uriVariables
     */
    private function existing(array $uriVariables): Product
    {
        $code = $uriVariables['code'] ?? null;

        if (!\is_string($code)) {
            throw new \LogicException('A write to an existing product needs its code in the path.');
        }

        $product = $this->entityManager->getRepository(Product::class)->findOneBy(['code' => $code]);

        if ($product === null) {
            throw new ProductNotFound($code);
        }

        return $product;
    }
}
