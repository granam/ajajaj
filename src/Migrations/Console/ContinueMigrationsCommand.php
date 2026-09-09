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
 * Applies pending migrations — what a deploy runs.
 *
 * Ours rather than the bundle's `migrations:continue` so the runner behind it is
 * {@see MigrationRunner}: an engine `nextras/migrations` does not drive repoints one service
 * and every caller here keeps working, which is the whole point of the seam.
 */
#[AsCommand(
    name: 'ajajaj:migrations:continue',
    description: 'Apply every migration that has not run yet.',
)]
class ContinueMigrationsCommand extends Command
{
    public function __construct(private readonly MigrationRunner $runner)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->runner->continue();

        new SymfonyStyle($input, $output)->success('Migrations applied.');

        return Command::SUCCESS;
    }
}
