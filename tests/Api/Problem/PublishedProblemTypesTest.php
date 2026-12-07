<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\Problem;

use Ajajaj\Api\Problem\ProblemTypeRegistry;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;

class PublishedProblemTypesTest extends KernelTestCase
{
    /**
     * What clients branch on. A failure here is a change of the public API, so edit this list
     * only when that change is meant. It names no class, so that no rename can touch it.
     */
    #[Test]
    public function the_published_types_and_titles_are_these(): void
    {
        $published = [];

        foreach (self::getContainer()->get(ProblemTypeRegistry::class)->all() as $type) {
            $published[$type->slug] = $type->title;
        }

        \ksort($published);

        self::assertSame([
            'api-format-not-supported' => 'API format not supported',
            'api-version-not-available' => 'API version not available',
            'api-version-not-supported' => 'API version not supported',
            'authentication-required' => 'Authentication required',
            'credentials-rejected' => 'Credentials rejected',
            'currency-not-priced' => 'Currency not priced',
            'cursor-unreadable' => 'Cursor unreadable',
            'filter-field-unknown' => 'Filter field unknown',
            'idempotency-key-reused' => 'Idempotency key reused',
            'idempotency-key-unusable' => 'Idempotency key unusable',
            'idempotency-store-unavailable' => 'Idempotency store unavailable',
            'permission-denied' => 'Permission denied',
            'product-not-found' => 'Product not found',
            'query-parameter-has-wrong-shape' => 'Query parameter has wrong shape',
            'query-parameter-invalid' => 'Query parameter invalid',
            'query-parameter-repeated' => 'Query parameter repeated',
            'query-parameter-unknown' => 'Query parameter unknown',
            'rate-limit-exceeded' => 'Rate limit exceeded',
            'request-already-in-flight' => 'Request already in flight',
            'request-body-unreadable' => 'Request body unreadable',
            'request-field-invalid' => 'Request field invalid',
            'request-has-several-problems' => 'Request has several problems',
            'request-media-type-not-supported' => 'Request media type not supported',
            'sort-field-unknown' => 'Sort field unknown',
        ], $published);
    }

    /** Without its own entry an error is published under its parent's type, or one made from its status. */
    #[Test]
    public function every_exception_a_client_can_receive_has_its_own_type(): void
    {
        $declared = self::getContainer()->get(ProblemTypeRegistry::class)->all();
        $checked = 0;
        $missing = [];
        $source = \dirname(__DIR__, 3) . '/src';

        foreach (Finder::create()->files()->path('/(^|\/)Exceptions\//')->name('*.php')->in($source) as $file) {
            $class = 'Ajajaj\\' . \str_replace('/', '\\', \substr($file->getRelativePathname(), 0, -4));

            if (!\is_subclass_of($class, ProvidesApiProblem::class)) {
                continue;
            }

            ++$checked;

            if (!isset($declared[$class])) {
                $missing[] = $class;
            }
        }

        self::assertNotSame(0, $checked);
        self::assertSame([], $missing);
    }
}
