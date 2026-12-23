<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Finance\TenantManagers;
use App\Finance\TenantSchema;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsCommand(name: 'app:user:create', description: 'Create an ordinary account and provision its finance database.')]
final class CreateUserCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $central, private readonly TenantSchema $schema, private readonly TenantManagers $tenants, private readonly ValidatorInterface $validator, private readonly UserPasswordHasherInterface $hasher)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$input->isInteractive() || !stream_isatty(\STDIN)) {
            $io->error('Use an interactive terminal.');

            return Command::INVALID;
        }
        $user = (new User())->setEmail($input->getArgument('email'));
        if (0 !== $this->validator->validate($user)->count()) {
            $io->error('Provide a valid, unused email address.');

            return Command::INVALID;
        }
        $question = (new Question('Password'))->setHidden(true)->setHiddenFallback(false)->setTrimmable(false);
        // A non-trimming hidden question preserves the terminal newline as well as spaces.
        $password = rtrim($io->askQuestion($question) ?? '', "\r\n");
        $errors = $this->validator->validate($password, User::passwordConstraints(true));
        if (0 !== $errors->count()) {
            $io->error((string) $errors[0]->getMessage());

            return Command::INVALID;
        }
        $user->setPassword($this->hasher->hashPassword($user, $password));
        $this->central->persist($user);
        $this->central->flush();
        $this->tenants->release($this->schema->provision($user));
        $io->success('Account and finance database created.');

        return Command::SUCCESS;
    }
}
