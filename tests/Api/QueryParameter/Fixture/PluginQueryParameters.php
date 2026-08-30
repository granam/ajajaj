<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\QueryParameter\Fixture;

use Ajajaj\Api\QueryParameter\DeclaresQueryParameters;
use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Api\QueryParameter\QueryParameter;

/**
 * A plugin's declaration, standing in for one this core does not ship.
 *
 * Deliberately outside `Ajajaj\Catalogue`: the property under test is that a module which
 * cannot edit the catalogue's code can still add a parameter the catalogue's endpoint
 * accepts. A fixture inside the module would prove only that the module can extend itself.
 *
 * `customerGroup` is the issue's own example — a Resolve-stage hook narrowing the catalogue
 * for wholesale customers — so the fixture is shaped like the first real consumer rather
 * than an arbitrary name. `warehouse` is its multi-value counterpart, present so the `[]`
 * spelling is exercised from outside the module that implements it.
 *
 * Registered in services_test.yaml rather than constructed by the test, because the tagged
 * iterator is built at compile time; a declaration the test instantiated would never be
 * collected and every assertion here would pass against a registry that had not seen it.
 */
final readonly class PluginQueryParameters implements DeclaresQueryParameters
{
    public function queryParameters(): array
    {
        return [
            new QueryParameter(
                name: 'customerGroup',
                operation: OperationName::ProductCollection,
                description: 'Prices and narrows the catalogue for a customer group.',
                schema: ['type' => 'string', 'example' => 'wholesale'],
            ),
            // Multi-value, so the `[]` convention is exercised by a module that cannot edit
            // the catalogue. Without this the only multi-value parameter in the suite is
            // core's own, and the mechanism would be proven only where it is also
            // implemented — the same gap `customerGroup` exists to close for single values.
            new QueryParameter(
                name: 'warehouse',
                operation: OperationName::ProductCollection,
                description: 'Keeps only products stocked in one of these warehouses.',
                schema: ['type' => 'string', 'example' => 'brno'],
                multiValue: true,
            ),
        ];
    }
}
