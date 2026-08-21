<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\MergePatch;

use Ajajaj\Api\MergePatch\MergePatchDocument;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The three states, at the level where they are actually distinguished.
 *
 * Tested here as well as through HTTP because this is the class that would silently stop
 * making the distinction — a refactor to a typed DTO would leave every endpoint test passing
 * on the values and only these assertions would fail.
 */
final class MergePatchDocumentTest extends TestCase
{
    #[Test]
    public function an_omitted_member_is_not_named(): void
    {
        $patch = new MergePatchDocument(['price' => 100]);

        self::assertFalse($patch->names('description'));
        self::assertFalse($patch->clears('description'));
    }

    #[Test]
    public function a_member_sent_as_null_is_named_and_clears(): void
    {
        $patch = new MergePatchDocument(['description' => null]);

        // The two states a nullable property collapses into one. Both reads are needed:
        // `names` alone cannot tell a clear from a set, `clears` alone cannot tell an
        // omission from a value.
        self::assertTrue($patch->names('description'));
        self::assertTrue($patch->clears('description'));
    }

    #[Test]
    public function an_empty_string_is_named_and_does_not_clear(): void
    {
        $patch = new MergePatchDocument(['description' => '']);

        self::assertTrue($patch->names('description'));
        self::assertFalse($patch->clears('description'));
        self::assertSame('', $patch->value('description'));
    }

    #[Test]
    public function a_nested_patch_is_read_one_level_down(): void
    {
        $patch = new MergePatchDocument(['translations' => ['cs' => ['name' => 'Krém']]]);

        self::assertSame(['cs'], $patch->patchAt('translations')->namedMembers());
        self::assertSame('Krém', $patch->patchAt('translations')->patchAt('cs')->value('name'));
    }

    #[Test]
    public function an_absent_branch_patches_nothing(): void
    {
        $patch = new MergePatchDocument(['price' => 100]);

        // An empty document rather than null, so a caller walks in unconditionally: absence
        // one level down means the same as absence at the top.
        self::assertSame([], $patch->patchAt('translations')->namedMembers());
    }

    #[Test]
    public function a_branch_sent_as_null_names_no_members_but_clears(): void
    {
        $patch = new MergePatchDocument(['translations' => ['pl' => null]]);
        $translations = $patch->patchAt('translations');

        self::assertTrue($translations->clears('pl'));
        self::assertSame([], $translations->patchAt('pl')->namedMembers());
    }
}
