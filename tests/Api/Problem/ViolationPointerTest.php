<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\Problem;

use Ajajaj\Api\Problem\ViolationPointer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ViolationPointerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function propertyPaths(): iterable
    {
        yield 'a plain property' => ['code', '/code'];
        yield 'a nested property' => ['variant.sku', '/variant/sku'];
        yield 'an indexed collection' => ['variants[0].sku', '/variants/0/sku'];
        yield 'a string-keyed collection' => ['translations[cs].slug', '/translations/cs/slug'];
        yield 'a locale with a region' => ['translations[de-AT].name', '/translations/de-AT/name'];
        // RFC 6901 §3, and the order matters: escaping `/` first would turn a literal `~1`
        // into a `/` on the way back out.
        yield 'a key holding a slash' => ['map[a/b].x', '/map/a~1b/x'];
        yield 'a key holding a tilde' => ['map[a~b].x', '/map/a~0b/x'];
    }

    #[Test]
    #[DataProvider('propertyPaths')]
    public function a_property_path_becomes_a_json_pointer(string $propertyPath, string $expected): void
    {
        self::assertSame($expected, ViolationPointer::fromPropertyPath($propertyPath));
    }

    #[Test]
    public function a_violation_about_the_whole_object_addresses_the_whole_document(): void
    {
        // RFC 6901: the empty pointer is the document itself, which is what a class-level
        // constraint such as UniqueEntity is about. `/` would name a member whose key is the
        // empty string, which is a different thing.
        self::assertSame('', ViolationPointer::fromPropertyPath(''));
    }
}
