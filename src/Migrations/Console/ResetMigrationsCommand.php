<?php

declare(strict_types=1);

namespace Ajajaj\Migrations\Console;

use Ajajaj\Migrations\MigrationRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Drops the schema and replays every migration onto it.
 *
 * **This destroys the database it runs against.** It exists because the test suite and
 * `make init-test` build their schema by replaying the real migration history rather than by
 * generating it — a migration that works only against a freshly generated schema is one that
 * fails on deploy, and only replaying them catches that.
 */
#[AsCommand(
    name: 'ajajaj:migrations:reset',
    description: 'Drop the schema and replay every migration. Destroys all data.',
)]
class ResetMigrationsCommand extends Command
{
    public function __construct(private readonly MigrationRunner $runner)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->runner->reset();

        new SymfonyStyle($input, $output)->success('Schema dropped and every migration replayed.');

        return Command::SUCCESS;
    }
}
