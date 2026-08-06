<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Command;

use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\Common\DataFixtures\Purger\ORMPurger;
use Doctrine\Bundle\FixturesBundle\Loader\SymfonyFixturesLoader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Loads development fixtures.
 *
 * Wraps doctrine:fixtures:load rather than replacing it, for one reason: **it refuses to
 * run outside dev and test.** Fixtures purge every table, and the difference between a
 * development database and production is one mistyped APP_ENV.
 */
#[AsCommand(
    name: 'ajajaj:fixtures:load',
    description: 'Replace the catalogue with development fixtures (dev/test only).',
)]
final class LoadFixturesCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SymfonyFixturesLoader $loader,
        private readonly string $environment,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'append',
            null,
            InputOption::VALUE_NONE,
            'Add fixtures without purging existing data.',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!\in_array($this->environment, ['dev', 'test'], true)) {
            $io->error(\sprintf(
                'Refusing to load fixtures in "%s" — they purge every table. Only dev and test are allowed.',
                $this->environment,
            ));

            return Command::FAILURE;
        }

        $fixtures = $this->loader->getFixtures();

        if ($fixtures === []) {
            $io->warning('No fixtures found.');

            return Command::SUCCESS;
        }

        $append = (bool) $input->getOption('append');

        $executor = new ORMExecutor($this->entityManager, $append ? null : new ORMPurger($this->entityManager));
        $executor->execute($fixtures, $append);

        $io->success(\sprintf(
            '%d fixture class(es) loaded%s.',
            \count($fixtures),
            $append ? ' (appended)' : ' after purge',
        ));

        return Command::SUCCESS;
    }
}
