<?php

declare(strict_types=1);

namespace Ajajaj\Tests\CodingRules;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The script behind `make check-no-final`. Which paths the build hands it is said in
 * `bin/check-no-final.sh`.
 */
class FinalDeclarationsCheckTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/ajajaj-final-' . \bin2hex(\random_bytes(6));
        (new Filesystem())->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    #[Test]
    public function it_names_every_final_declaration_by_file_and_line(): void
    {
        $this->write(
            'nested/Sealed.php',
            "<?php\nfinal class Sealed\n{\n    final public const int A = 1;\n\n    final public function seal(): void {}\n}\n",
        );
        $this->write('script', "#!/usr/bin/env php\n<?php\n\nfinal readonly class InAScript {}\n");

        [$exitCode, $output] = $this->check($this->directory);

        self::assertSame(1, $exitCode, $output);

        foreach (['nested/Sealed.php:2', 'nested/Sealed.php:4', 'nested/Sealed.php:6', 'script:4'] as $place) {
            self::assertStringContainsString($place, $output);
        }
    }

    #[Test]
    public function the_word_alone_is_not_a_declaration(): void
    {
        $this->write(
            'Open.php',
            "<?php\n// the final word\n/** final */\nclass Open\n{\n    public string \$final = 'final class Quoted';\n}\n",
        );
        $this->write('notes.md', "<?php\nfinal class QuotedInNotes {}\n");

        self::assertSame([0, ''], $this->check($this->directory));
    }

    /**
     * PHP lets the word name a class constant, a case, a method or an argument.
     */
    #[Test]
    public function the_word_used_as_a_name_is_not_a_declaration(): void
    {
        $this->write('State.php', "<?php\nenum State\n{\n    case Final;\n}\n");
        $this->write(
            'Names.php',
            "<?php\nclass Names\n{\n    public const int FINAL = 1;\n\n    public function final(): int\n    {\n"
            . "        return max(final: Names::FINAL);\n    }\n}\n",
        );

        self::assertSame([0, ''], $this->check($this->directory));
    }

    #[Test]
    public function a_script_is_recognised_whatever_its_php_shebang(): void
    {
        $this->write('with-options', "#!/usr/bin/env -S php -d memory_limit=-1\n<?php\nfinal class First {}\n");
        $this->write('windows-ends', "#!/usr/bin/php\r\n<?php\r\nfinal class Second {}\r\n");
        $this->write('no-shebang', "<?php\nfinal class Third {}\n");
        $this->write('frankenphp', "#!/usr/local/bin/frankenphp php-cli\n<?php\nfinal class Fourth {}\n");
        // Only the first line says what a script is.
        $this->write(
            'shell',
            "#!/usr/bin/env bash\n# writes php\ncat > stub <<'STUB'\n<?php final class Stub {} ?>\nSTUB\n",
        );

        [$exitCode, $output] = $this->check($this->directory);

        self::assertSame(1, $exitCode, $output);

        foreach (['with-options:3', 'windows-ends:3', 'no-shebang:2', 'frankenphp:3'] as $place) {
            self::assertStringContainsString($place, $output);
        }

        self::assertStringNotContainsString('shell', $output);
    }

    /**
     * PHP refuses this with a `CompileError`, which catching `ParseError` lets through.
     */
    #[Test]
    public function a_modifier_php_refuses_never_reads_as_clean(): void
    {
        $this->write('Both.php', "<?php\nabstract final class Both {}\n");

        [$exitCode, $output] = $this->check($this->directory);

        self::assertSame(2, $exitCode, $output);
        self::assertStringContainsString('Both.php', $output);
    }

    #[Test]
    public function a_file_php_cannot_parse_never_reads_as_clean(): void
    {
        $this->write('Broken.php', "<?php\nclass {\n");

        [$exitCode, $output] = $this->check($this->directory);

        self::assertSame(2, $exitCode, $output);
        self::assertStringContainsString('Broken.php', $output);
    }

    #[Test]
    public function a_file_may_be_named_on_its_own(): void
    {
        $this->write('config.php', "<?php\nfinal class InOneFile {}\n");

        [$exitCode, $output] = $this->check($this->directory . '/config.php');

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('config.php:2', $output);
    }

    #[Test]
    public function a_path_that_does_not_exist_never_reads_as_clean(): void
    {
        [$exitCode, $output] = $this->check($this->directory . '/no-such-directory');

        self::assertSame(2, $exitCode, $output);
    }

    private function write(string $file, string $contents): void
    {
        (new Filesystem())->dumpFile($this->directory . '/' . $file, $contents);
    }

    /**
     * @return array{int, string} the exit code, and what it printed
     */
    private function check(string ...$paths): array
    {
        $script = \dirname(__DIR__, 2) . '/bin/list-final-declarations.php';
        $command = [\PHP_BINARY, $script, ...\array_values($paths)];
        $process = \proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = \stream_get_contents($pipes[1]) . \stream_get_contents($pipes[2]);

        return [\proc_close($process), $output];
    }
}
