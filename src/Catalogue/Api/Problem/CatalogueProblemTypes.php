<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Problem;

use Ajajaj\Api\Problem\DeclaresProblemTypes;
use Ajajaj\Api\Problem\ProblemType;
use Ajajaj\Catalogue\Api\Exceptions\CurrencyNotPriced;
use Ajajaj\Catalogue\Api\Exceptions\CursorUnreadable;
use Ajajaj\Catalogue\Api\Exceptions\FilterFieldUnknown;
use Ajajaj\Catalogue\Api\Exceptions\ProductNotFound;
use Ajajaj\Catalogue\Api\Exceptions\QueryParameterInvalid;
use Ajajaj\Catalogue\Api\Exceptions\QueryParameterUnknown;
use Ajajaj\Catalogue\Api\Exceptions\SortFieldUnknown;
use Ajajaj\Catalogue\Api\QueryParameter\Exceptions\QueryParameterHasWrongShape;
use Ajajaj\Catalogue\Api\QueryParameter\Exceptions\QueryParameterRepeated;

/** The one place the catalogue's problem types are named. Editing a name changes the public API. */
readonly class CatalogueProblemTypes implements DeclaresProblemTypes
{
    public function problemTypes(): array
    {
        return [
            CurrencyNotPriced::class => new ProblemType('currency-not-priced', 'Currency not priced'),
            CursorUnreadable::class => new ProblemType('cursor-unreadable', 'Cursor unreadable'),
            FilterFieldUnknown::class => new ProblemType('filter-field-unknown', 'Filter field unknown'),
            ProductNotFound::class => new ProblemType('product-not-found', 'Product not found'),
            QueryParameterHasWrongShape::class => new ProblemType('query-parameter-has-wrong-shape', 'Query parameter has wrong shape'),
            QueryParameterInvalid::class => new ProblemType('query-parameter-invalid', 'Query parameter invalid'),
            QueryParameterRepeated::class => new ProblemType('query-parameter-repeated', 'Query parameter repeated'),
            QueryParameterUnknown::class => new ProblemType('query-parameter-unknown', 'Query parameter unknown'),
            SortFieldUnknown::class => new ProblemType('sort-field-unknown', 'Sort field unknown'),
        ];
    }
}
