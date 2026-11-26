<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Console;

use Ajajaj\Identity\AdminUserFactory;
use Ajajaj\Identity\Exceptions\RoleNotFound;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Creates the first administrator — how a fresh installation gets someone who may write.
 *
 * **A command rather than a fixture or a migration**, and each alternative fails differently
 * (docs/auth.md). A migration would bake one password hash into a history that
 * `migrations:reset` replays on every developer machine and every CI run, so every
 * installation would share a known credential — and a migration cannot prompt for a better
 * one. A fixture cannot do it at all: DoctrineFixturesBundle is registered for dev and test
 * only, so it is structurally absent from the one environment where this question is hard.
 *
 * **It fails closed.** Until someone runs this, a fresh production database has no
 * administrator and every write answers 401. That is the correct failure: the alternative is
 * an installation that ships with an account somebody else also knows about.
 *
 * The password is prompted for rather than taken as an option, so it does not land in shell
 * history, in `ps` output, or in a CI log. `--password` exists anyway for automated
 * provisioning, where the caller has already decided how to keep it secret.
 */
#[AsCommand(
    name: 'ajajaj:admin:create',
    description: 'Create an administrator who may write to the catalogue.',
)]
class CreateAdminUserCommand extends Command
{
    private const string DEFAULT_ROLE = 'super-admin';

    public function __construct(
        private readonly AdminUserFactory $adminUsers,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'The address this account logs in with')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'Prompted for when omitted, which is the safer way')
            ->addOption('display-name', null, InputOption::VALUE_REQUIRED, 'How this administrator is shown in the admin')
            ->addOption('role', null, InputOption::VALUE_REQUIRED, 'The role to grant', self::DEFAULT_ROLE);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $style = new SymfonyStyle($input, $output);

        $email = $this->ask($style, $input, 'email', 'E-mail');
        $displayName = $this->ask($style, $input, 'display-name', 'Display name');
        $role = $input->getOption('role');
        \assert(\is_string($role));

        if ($this->adminUsers->accountExists($email)) {
            // Refused rather than updated: "create" that quietly resets an existing
            // administrator's password is how an account gets taken over by someone who only
            // meant to add one.
            $style->error(\sprintf('An account with e-mail "%s" already exists.', $email));

            return Command::FAILURE;
        }

        $password = $this->password($style, $input);

        try {
            $created = $this->adminUsers->create($email, $password, $displayName, $role);
        } catch (RoleNotFound $missing) {
            $style->error($missing->getMessage());

            return Command::FAILURE;
        }

        $this->entityManager->flush();

        $style->success(\sprintf('Created %s with the role "%s".', $email, $role));

        // Shown once, because only its hash is stored and nothing can recover it afterwards.
        $style->writeln('Its API token, which is not recoverable and is shown only now:');
        $style->writeln('');
        $style->writeln('  ' . $created['token']);
        $style->writeln('');
        $style->writeln('Send it as: <comment>Authorization: Bearer ' . $created['token'] . '</comment>');

        return Command::SUCCESS;
    }

    private function ask(SymfonyStyle $style, InputInterface $input, string $option, string $label): string
    {
        $given = $input->getOption($option);

        if (\is_string($given) && $given !== '') {
            return $given;
        }

        // The console API is `mixed` on both sides — an option's value and an answer's — so
        // both are narrowed here, where they enter, rather than cast and hoped for.
        $answered = $style->ask($label, null, static function (mixed $answer): string {
            $given = \is_string($answer) ? \trim($answer) : '';

            if ($given === '') {
                throw new \RuntimeException('This cannot be empty.');
            }

            return $given;
        });

        \assert(\is_string($answered));

        return $answered;
    }

    private function password(SymfonyStyle $style, InputInterface $input): string
    {
        $given = $input->getOption('password');

        if (\is_string($given) && $given !== '') {
            return $given;
        }

        $question = new Question('Password');
        // Hidden, so it does not appear on screen or in a terminal recording. Not falling
        // back to a visible prompt: an environment that cannot hide input is one where the
        // password would be captured, and failing is better than capturing it.
        $question->setHidden(true);
        $question->setHiddenFallback(false);
        $question->setValidator(static function (mixed $answer): string {
            if (!\is_string($answer) || \strlen($answer) < 12) {
                throw new \RuntimeException('A password of at least 12 characters, please.');
            }

            return $answer;
        });

        $answered = $style->askQuestion($question);
        \assert(\is_string($answered));

        return $answered;
    }
}
