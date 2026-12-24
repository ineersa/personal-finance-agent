<?php

declare(strict_types=1);

namespace App\Backup;

use Amp\CancelledException;
use Amp\Process\Process;
use Amp\TimeoutCancellation;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Looks every five minutes, so the first backup comes soon after the computer was switched on.
 *
 * The backup runs in its own process: the worker handles imports in the same thread and must keep renewing their leases.
 */
#[AsPeriodicTask('5 minutes', from: '2020-01-01 00:00:00 UTC')]
final readonly class BackupSchedule
{
    private const int TIMEOUT_SECONDS = 3600;
    /** Nobody reads the output, and what libraries print can contain signed addresses. */
    private const string COMMAND = 'exec php bin/console '.BackupCommand::NAME.' --no-interaction >/dev/null 2>&1';

    public function __construct(
        private BackupStatus $status,
        private LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%')] private string $directory,
    ) {
    }

    public function __invoke(): void
    {
        if (!$this->status->isDue()) {
            return;
        }
        $process = Process::start(self::COMMAND, $this->directory);
        try {
            $exit = $process->join(new TimeoutCancellation(self::TIMEOUT_SECONDS));
        } catch (CancelledException) {
            $process->kill();
            $this->status->failed('The backup was stopped because it took longer than an hour.');
            $exit = BackupCommand::REPORTED;
        }
        if (BackupCommand::SUCCESS === $exit) {
            return;
        }
        if (BackupCommand::REPORTED !== $exit) {
            $this->status->failed(\sprintf('The backup process ended unexpectedly (exit code %d).', $exit));
        }
        $this->logger->error('Backup: '.($this->status->read()['error']['message'] ?? 'failed.'));
    }
}
