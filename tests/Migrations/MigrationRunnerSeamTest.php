<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Migrations;

use Ajajaj\Migrations\Console\ContinueMigrationsCommand;
use Ajajaj\Migrations\Console\CreateMigrationCommand;
use Ajajaj\Migrations\Console\ResetMigrationsCommand;
use Ajajaj\Migrations\Exceptions\MigrationLabelUnusable;
use Ajajaj\Migrations\MigrationRunner;
use Ajajaj\Migrations\NextrasMigrationRunner;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * PostgreSQL is the committed engine, but every point where that choice binds has to be a
 * seam a port implements rather than a weld it forks. The migration runner is one of them,
 * and not for the reason it looks like: `nextras/migrations` ships drivers for `mysql` and
 * `pgsql` only, and its bundle resolves the driver against a compile-time map holding just
 * those two — so an engine outside that map cannot apply a single migration, whatever the
 * SQL in the files says.
 *
 * What these pin down is the part that is not self-enforcing. Nextras working is proven by
 * the whole suite, which builds its schema through {@see ResetMigrationsCommand}; what would
 * fail silently is the *seam* — a command reaching for the concrete runner, or the interface
 * losing a method a caller needs. Either would leave PostgreSQL working perfectly and a port
 * with nothing to implement against.
 *
 * Assertions are therefore against {@see MigrationRunner} rather than the nextras class
 * wherever the property under test is the seam: a test demanding nextras from a substituted
 * runner would fail the very port this exists to enable.
 */
class MigrationRunnerSeamTest extends KernelTestCase
{
    /**
     * The dotted id is what a port repoints, so it has to exist and it has to answer with
     * something implementing the interface. Asserting the *class* rather than using
     * `assertInstanceOf` is deliberate: the container's return type is already narrow enough
     * for static analysis to call an instance check tautological, while the class name is a
     * fact about the wiring that a repoint genuinely changes.
     */
    #[Test]
    public function the_dotted_id_answers_with_nextras_by_default(): void
    {
        self::bootKernel();

        self::assertSame(
            NextrasMigrationRunner::class,
            self::getContainer()->get('ajajaj.migrations.runner')::class,
        );
        self::assertContains(
            MigrationRunner::class,
            \class_implements(NextrasMigrationRunner::class) ?: [],
            'The default implements the seam, so repointing the id keeps every caller working.',
        );
    }

    /**
     * @return list<array{class-string, string}>
     */
    public static function commands(): array
    {
        return [
            [ContinueMigrationsCommand::class, 'ajajaj:migrations:continue'],
            [ResetMigrationsCommand::class, 'ajajaj:migrations:reset'],
            [CreateMigrationCommand::class, 'ajajaj:migrations:create'],
        ];
    }

    /**
     * Every command depends on the interface and never on the implementation — the property
     * that makes repointing the service enough. A constructor type-hint that drifted to
     * `NextrasMigrationRunner` would keep working here and silently ignore a port's runner.
     *
     * @param class-string $command
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('commands')]
    public function a_command_depends_on_the_interface_not_the_implementation(
        string $command,
        string $name,
    ): void {
        $constructor = new \ReflectionClass($command)->getConstructor();
        self::assertNotNull($constructor, $command . ' takes its runner by constructor.');

        $types = \array_map(
            static function (\ReflectionParameter $parameter): ?string {
                $type = $parameter->getType();

                return $type instanceof \ReflectionNamedType ? $type->getName() : null;
            },
            $constructor->getParameters(),
        );

        self::assertContains(MigrationRunner::class, $types);
        self::assertNotContains(NextrasMigrationRunner::class, $types);

        $kernel = self::bootKernel();
        self::assertTrue(
            new Application($kernel)->has($name),
            $name . ' is registered, so the callers in the Makefile and bin/ resolve.',
        );
    }

    /**
     * A label reaches the filename from a console argument, and the callers find the file with
     * a shell glob — `make create-migration` matches `*-rename-me.sql`. So it is slugged rather
     * than trusted: spaces and diacritics would break the glob long before anyone minded how
     * the name looked.
     */
    #[Test]
    public function a_label_is_slugged_into_the_filename(): void
    {
        $kernel = self::bootKernel();

        $tester = new CommandTester(
            new Application($kernel)->find('ajajaj:migrations:create'),
        );
        $before = self::migrationFiles();

        try {
            $tester->execute(['group' => 'structures', 'label' => 'Přidat sloupec s mezerami']);
            $tester->assertCommandIsSuccessful();

            self::assertStringEndsWith(
                '-pridat-sloupec-s-mezerami.sql',
                \trim($tester->getDisplay()),
            );
        } finally {
            self::removeMigrationsAddedSince($before);
        }
    }

    /**
     * Refused rather than silently renamed: the label is the only human-readable part of the
     * filename, so a migration named after a placeholder is one nobody finds again.
     */
    #[Test]
    public function a_label_that_slugs_to_nothing_is_refused(): void
    {
        $kernel = self::bootKernel();

        $tester = new CommandTester(
            new Application($kernel)->find('ajajaj:migrations:create'),
        );

        $before = self::migrationFiles();

        try {
            $tester->execute(['group' => 'structures', 'label' => '+++']);
            self::fail('An unusable label is refused.');
        } catch (MigrationLabelUnusable) {
            // The property worth pinning is the *ordering*: the refusal happens before
            // anything touches the filesystem, so a refactor moving the slug after the write
            // fails here rather than leaving a temp file behind.
            self::assertSame($before, self::migrationFiles());
        }
    }

    /**
     * The generated path is what `bin/check-missing-migrations.sh` reads back, so the command
     * must print it and nothing else — anything extra on stdout is taken for the path.
     */
    #[Test]
    public function creating_a_migration_prints_only_the_path_it_wrote(): void
    {
        $kernel = self::bootKernel();

        $tester = new CommandTester(
            new Application($kernel)->find('ajajaj:migrations:create'),
        );
        $before = self::migrationFiles();

        try {
            $tester->execute(['group' => 'structures', 'label' => 'seam-test-probe']);
            $tester->assertCommandIsSuccessful();

            $printed = \trim($tester->getDisplay());

            // One line and nothing else: the shell caller reads this as the path.
            self::assertCount(1, \explode("\n", $printed));
            self::assertFileExists($printed, 'The single line printed is the path written.');
            self::assertStringEndsWith('-seam-test-probe.sql', $printed);
        } finally {
            self::removeMigrationsAddedSince($before);
        }
    }

    /**
     * Cleanup is by directory difference rather than by the path the command printed: a test
     * that fails *before* it has a usable path would otherwise leave a real migration behind,
     * and nextras replays every file it finds — so a stray one breaks every later reset and
     * `make check-empty-migrations`.
     *
     * The directory is asked of the configuration rather than rebuilt from `__DIR__`, because
     * `AJAJAJ_MIGRATIONS_DIR` moves the whole set — `compose.mariadb.yaml` really does point it
     * elsewhere — and a hardcoded path would then clean a directory nothing writes to while the
     * real one accumulated stray migrations.
     *
     * It asks *our* configuration rather than the bundle's, which still exists and still
     * answers: reading the one the runner does not use would keep this passing while cleaning
     * a directory nothing wrote to.
     *
     * @return list<string>
     */
    private static function migrationFiles(): array
    {
        $configuration = self::getContainer()->get('ajajaj.migrations.configuration');

        foreach ($configuration->getGroups() as $group) {
            if ($group->name === 'structures') {
                return \glob($group->directory . '/*') ?: [];
            }
        }

        self::fail('The "structures" migration group is configured.');
    }

    /**
     * @param list<string> $before
     */
    private static function removeMigrationsAddedSince(array $before): void
    {
        foreach (\array_diff(self::migrationFiles(), $before) as $added) {
            @\unlink($added);
        }
    }
}
