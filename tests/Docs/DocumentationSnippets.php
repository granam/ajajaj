<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Docs;

use Symfony\Component\Finder\Finder;

/**
 * Fills a page's code blocks from the files they quote, so every snippet is a file the suite runs.
 *
 * A block follows a marker line, `<!-- snippet: tests/Docs/Example/Foo.php -->`, which may name a
 * region with `#name`: the lines between `// region name` and `// endregion` (`#` in YAML).
 * Region marker lines never reach the page.
 */
class DocumentationSnippets
{
    public const string PAGES = 'documentation';

    private const string MARKER_PATTERN = '/^<!-- snippet: (?<path>[^#\s]+)(?:#(?<region>[\w-]+))? -->$/';

    private const string REGION_START_PATTERN = '/^\s*(?:\/\/|#) region (?<name>[\w-]+)\s*$/';

    private const string REGION_END_PATTERN = '/^\s*(?:\/\/|#) endregion\s*$/';

    private const string FENCE = '```';

    private const string ANY_FENCE_PATTERN = '/^\s*(?:```|~~~)/';

    private const string ANY_MARKER_PATTERN = '/^[\s>*+-]*(?:\d+[.)]\s*)?<!--\s*snippet/';

    private const string CLOSING_FENCE_PATTERN = '/^ {0,3}`{3,}\s*$/';

    public function __construct(
        private readonly string $projectRoot,
    ) {}

    /**
     * @return list<string> paths relative to the project root, sorted
     */
    public function pages(): array
    {
        $pages = [];

        foreach (Finder::create()->files()->name('*.md')->in($this->projectRoot . '/' . self::PAGES)->sortByName() as $page) {
            $pages[] = self::PAGES . '/' . $page->getRelativePathname();
        }

        return $pages;
    }

    /**
     * @throws \RuntimeException when a marker is misspelt or names a file or region that does not exist, a
     *                           block is not closed, or a block follows no marker: a typed block would be
     *                           checked by nothing
     */
    public function render(string $markdown): string
    {
        $lines = \explode("\n", $markdown);
        $rendered = [];
        $lineCount = \count($lines);

        for ($index = 0; $index < $lineCount; ++$index) {
            if (\preg_match(self::ANY_FENCE_PATTERN, $lines[$index]) === 1) {
                throw new \RuntimeException(\sprintf(
                    'The code block on line %d quotes no file: put a snippet marker on the line right above it.',
                    $index + 1,
                ));
            }

            $rendered[] = $lines[$index];

            if (\preg_match(self::MARKER_PATTERN, $lines[$index], $marker) !== 1) {
                if (\preg_match(self::ANY_MARKER_PATTERN, $lines[$index]) === 1) {
                    throw new \RuntimeException(\sprintf(
                        'The snippet marker on line %d is misspelt; it must read exactly `<!-- snippet: path[#region] -->`.',
                        $index + 1,
                    ));
                }

                continue;
            }

            $next = $lines[$index + 1] ?? null;

            if ($next !== null && \preg_match(self::ANY_FENCE_PATTERN, $next) === 1) {
                if (\preg_match('/^```(?!`)/', $next) !== 1) {
                    throw new \RuntimeException(\sprintf('The code block on line %d must open with exactly ```.', $index + 2));
                }

                $index = $this->closingFenceOf($lines, $index + 1);
            }

            \array_push(
                $rendered,
                self::FENCE . $this->languageOf($marker['path']),
                ...$this->quote($marker['path'], $marker['region'] ?? ''),
            );
            $rendered[] = self::FENCE;
        }

        return \implode("\n", $rendered);
    }

    /**
     * @param list<string> $lines
     */
    private function closingFenceOf(array $lines, int $opening): int
    {
        $lineCount = \count($lines);

        for ($index = $opening + 1; $index < $lineCount; ++$index) {
            if (\preg_match(self::CLOSING_FENCE_PATTERN, $lines[$index]) === 1) {
                return $index;
            }
        }

        throw new \RuntimeException(\sprintf('The code block opened on line %d is never closed.', $opening + 1));
    }

    /**
     * @return list<string>
     */
    private function quote(string $path, string $region): array
    {
        $source = @\file_get_contents($this->projectRoot . '/' . $path);

        if ($source === false) {
            throw new \RuntimeException(\sprintf('A snippet quotes "%s", which does not exist.', $path));
        }

        $lines = \explode("\n", \rtrim($source, "\n"));

        if ($region !== '') {
            $lines = $this->regionOf($lines, $region, $path);
        }

        $quoted = $this->dedented(\array_values(\array_filter(
            $lines,
            static fn(string $line): bool => \preg_match(self::REGION_START_PATTERN, $line) !== 1
                && \preg_match(self::REGION_END_PATTERN, $line) !== 1,
        )));

        if (\preg_grep(self::CLOSING_FENCE_PATTERN, $quoted) !== []) {
            throw new \RuntimeException(\sprintf('"%s" holds a fence line of its own, which would end the quoting block early.', $path));
        }

        return $quoted;
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function regionOf(array $lines, string $region, string $path): array
    {
        $start = null;

        foreach ($lines as $index => $line) {
            if ($start === null) {
                if (\preg_match(self::REGION_START_PATTERN, $line, $match) === 1 && $match['name'] === $region) {
                    $start = $index + 1;
                }

                continue;
            }

            if (\preg_match(self::REGION_END_PATTERN, $line) === 1) {
                return \array_slice($lines, $start, $index - $start);
            }
        }

        throw new \RuntimeException(\sprintf(
            $start === null ? 'A snippet quotes the region "%s" of "%s", which has none.' : 'The region "%s" of "%s" is never closed.',
            $region,
            $path,
        ));
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function dedented(array $lines): array
    {
        $indents = [];

        foreach ($lines as $line) {
            if (\trim($line) !== '') {
                $indents[] = \strlen($line) - \strlen(\ltrim($line, ' '));
            }
        }

        $indent = $indents === [] ? 0 : \min($indents);

        return \array_map(static fn(string $line): string => \substr($line, $indent), $lines);
    }

    private function languageOf(string $path): string
    {
        $extension = \pathinfo($path, \PATHINFO_EXTENSION);

        return $extension === 'yml' ? 'yaml' : $extension;
    }
}
