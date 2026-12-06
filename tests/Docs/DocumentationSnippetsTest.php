<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Docs;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class DocumentationSnippetsTest extends TestCase
{
    private const string MARKER = '<!-- snippet: Quoted.php#greet -->';

    private function snippets(): DocumentationSnippets
    {
        return new DocumentationSnippets(__DIR__ . '/Fixture');
    }

    private function page(string ...$block): string
    {
        return \implode("\n", ['Intro.', '', self::MARKER, ...$block, '', 'Outro.', '']);
    }

    /**
     * @return list<string>
     */
    private function greetBlock(): array
    {
        return ['```php', 'public function greet(): string', '{', "    return 'hello';", '}', '```'];
    }

    #[Test]
    public function a_marker_with_no_block_gets_one(): void
    {
        self::assertSame($this->page(...$this->greetBlock()), $this->snippets()->render($this->page()));
    }

    #[Test]
    public function a_block_that_drifted_from_its_source_is_rewritten(): void
    {
        $drifted = $this->page('```php', 'public function greet(): string', '{', "    return 'hi';", '}', '```');

        self::assertSame($this->page(...$this->greetBlock()), $this->snippets()->render($drifted));
    }

    #[Test]
    public function a_block_in_sync_is_left_as_it_is(): void
    {
        $page = $this->page(...$this->greetBlock());

        self::assertSame($page, $this->snippets()->render($page));
    }

    #[Test]
    public function a_whole_file_is_quoted_without_its_region_markers(): void
    {
        $rendered = $this->snippets()->render("<!-- snippet: Quoted.php -->\n");

        self::assertStringContainsString("class Quoted\n{\n    public function greet()", $rendered);
        self::assertStringNotContainsString('region', $rendered);
    }

    #[Test]
    public function a_missing_file_is_refused(): void
    {
        $this->expectExceptionMessage('A snippet quotes "absent.php", which does not exist.');

        $this->snippets()->render('<!-- snippet: absent.php -->');
    }

    #[Test]
    public function a_missing_region_is_refused(): void
    {
        $this->expectExceptionMessage('A snippet quotes the region "absent" of "Quoted.php", which has none.');

        $this->snippets()->render('<!-- snippet: Quoted.php#absent -->');
    }

    #[Test]
    public function an_unclosed_region_is_refused(): void
    {
        $this->expectExceptionMessage('The region "unclosed" of "Quoted.php" is never closed.');

        $this->snippets()->render('<!-- snippet: Quoted.php#unclosed -->');
    }

    #[Test]
    public function an_unclosed_block_is_refused(): void
    {
        $this->expectExceptionMessage('The code block opened on line 2 is never closed.');

        $this->snippets()->render(self::MARKER . "\n```php\nreturn;\n");
    }

    #[Test]
    public function a_block_with_no_marker_is_refused(): void
    {
        $this->expectExceptionMessage('The code block on line 3 quotes no file');

        $this->snippets()->render("Intro.\n\n```php\nreturn;\n```\n");
    }

    /**
     * A formatter adding that blank line would otherwise leave the old block below a fresh one, unchecked.
     */
    #[Test]
    public function a_block_separated_from_its_marker_is_refused(): void
    {
        $this->expectExceptionMessage('The code block on line 3 quotes no file');

        $this->snippets()->render(\implode("\n", [self::MARKER, '', ...$this->greetBlock()]));
    }

    #[Test]
    public function a_block_opened_with_a_longer_fence_is_refused(): void
    {
        $this->expectExceptionMessage('The code block on line 2 must open with exactly ```');

        $this->snippets()->render("<!-- snippet: Quoted.php -->\n````php\nold\n````\n");
    }

    #[Test]
    public function a_quoted_file_holding_a_fence_is_refused(): void
    {
        $this->expectExceptionMessage('"Fenced.md" holds a fence line of its own');

        $this->snippets()->render('<!-- snippet: Fenced.md -->');
    }

    #[Test]
    public function the_marker_may_be_named_in_prose(): void
    {
        $page = 'Put `<!-- snippet: path -->` right above the block.';

        self::assertSame($page, $this->snippets()->render($page));
    }

    #[Test]
    public function a_block_closed_by_an_indented_fence_ends_there(): void
    {
        $rendered = $this->snippets()->render("<!-- snippet: Quoted.php#greet -->\n```php\nold\n  ```\nKept prose.");

        self::assertStringEndsWith("```\nKept prose.", $rendered);
    }

    #[Test]
    public function a_misspelt_marker_in_a_list_item_is_refused(): void
    {
        $this->expectExceptionMessage('The snippet marker on line 1 is misspelt');

        $this->snippets()->render('- <!-- snippet: Quoted.php -->');
    }

    #[Test]
    public function a_misspelt_marker_is_refused(): void
    {
        $this->expectExceptionMessage('The snippet marker on line 1 is misspelt');

        $this->snippets()->render('<!-- snippet: Quoted.php --> ');
    }

    #[Test]
    public function every_page_quotes_only_examples(): void
    {
        $projectRoot = \dirname(__DIR__, 2);
        $snippets = new DocumentationSnippets($projectRoot);
        $quoted = [];

        foreach ($snippets->pages() as $page) {
            \preg_match_all('/^<!-- snippet: ([^#\s]+)/m', (string) \file_get_contents($projectRoot . '/' . $page), $paths);
            \array_push($quoted, ...$paths[1]);
        }

        self::assertNotSame([], $quoted);
        self::assertSame([], \array_values(\array_filter(
            $quoted,
            // A missing file is reported by the drift test, with a clearer message.
            static fn(string $path): bool => ($resolved = \realpath($projectRoot . '/' . $path)) !== false
                && !\str_starts_with($resolved, $projectRoot . '/tests/Docs/Example/'),
        )));
    }

    #[Test]
    public function every_page_quotes_its_files_as_they_are_now(): void
    {
        $projectRoot = \dirname(__DIR__, 2);
        $snippets = new DocumentationSnippets($projectRoot);
        $drifted = [];

        foreach ($snippets->pages() as $page) {
            $current = (string) \file_get_contents($projectRoot . '/' . $page);

            if ($snippets->render($current) !== $current) {
                $drifted[] = $page;
            }
        }

        self::assertNotSame([], $snippets->pages());
        self::assertSame([], $drifted, 'Run `make sync-doc-snippets`, then read what changed: the prose around a block may be wrong now too.');
    }
}
