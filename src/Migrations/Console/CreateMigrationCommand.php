<?php

declare(strict_types=1);

namespace Ajajaj\Migrations\Console;

use Ajajaj\Migrations\MigrationRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes a migration holding the difference between the entities and the migrated schema.
 *
 * **Prints the path it wrote and nothing else**, because that is the contract its callers
 * rely on: `make create-migration` renames the file, and `bin/check-missing-migrations.sh`
 * reads it back and fails when it is non-empty. Anything else on stdout would be taken for
 * the path.
 */
#[AsCommand(
    name: 'ajajaj:migrations:create',
    description: 'Write a migration for the entity changes no migration covers yet.',
)]
class CreateMigrationCommand extends Command
{
    public function __construct(private readonly MigrationRunner $runner)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('group', InputArgument::REQUIRED, 'The migration group, e.g. structures')
            ->addArgument('label', InputArgument::REQUIRED, 'Short description, used in the filename')
            ->setHelp('Prints the path of the created file to standard output.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $group = $input->getArgument('group');
        $label = $input->getArgument('label');
        \assert(\is_string($group));
        \assert(\is_string($label));

        $output->writeln($this->runner->create($group, $label));

        return Command::SUCCESS;
    }
}
