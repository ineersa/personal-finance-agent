<?php

declare(strict_types=1);

namespace App\Backup;

use Symfony\Component\Clock\DatePoint;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/** The last success and the last error, in a small file next to the databases. */
final readonly class BackupStatus
{
    private const string RETRY_AFTER = '-30 minutes';
    private const string STALE_AFTER = '-2 days';

    public function __construct(
        private Filesystem $files,
        #[Autowire('%kernel.project_dir%/var/data/backup.json')] private string $path,
        #[Autowire('%env(BACKUP_BUCKET)%')] private string $bucket,
    ) {
    }

    /** One backup per day (UTC), and half an hour between attempts. */
    public function isDue(): bool
    {
        if ('' === $this->bucket) {
            return false;
        }
        ['success' => $success, 'error' => $error] = $this->read();

        return self::day($success['at'] ?? null) !== self::day('now')
            && (null === $error || new DatePoint($error['at']) < new DatePoint(self::RETRY_AFTER));
    }

    public function succeeded(string $name, int $bytes): void
    {
        $this->write(['success' => ['at' => self::now(), 'name' => $name, 'bytes' => $bytes], 'error' => null]);
    }

    public function failed(string $message): void
    {
        $this->write(['error' => ['at' => self::now(), 'message' => $message]] + $this->read());
    }

    /** @return array{success: ?array{at: string, name: string, bytes: int}, error: ?array{at: string, message: string}} */
    public function read(): array
    {
        return is_file($this->path) ? json_decode($this->files->readFile($this->path), true, flags: \JSON_THROW_ON_ERROR) : ['success' => null, 'error' => null];
    }

    /** @return array{enabled: bool, stale: bool, success: ?array{at: string, name: string, bytes: int}, error: ?array{at: string, message: string}} */
    public function summary(): array
    {
        $status = $this->read();

        return [
            'enabled' => '' !== $this->bucket,
            'stale' => null !== $status['success'] && new DatePoint($status['success']['at']) < new DatePoint(self::STALE_AFTER),
        ] + $status;
    }

    /** @param array{success: ?array{at: string, name: string, bytes: int}, error: ?array{at: string, message: string}} $status */
    private function write(array $status): void
    {
        $this->files->dumpFile($this->path, json_encode($status, \JSON_THROW_ON_ERROR));
    }

    private static function now(): string
    {
        return new DatePoint('now', new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }

    private static function day(?string $time): ?string
    {
        return null === $time ? null : new DatePoint($time)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
    }
}
