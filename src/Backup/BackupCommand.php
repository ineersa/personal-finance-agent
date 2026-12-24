<?php

declare(strict_types=1);

namespace App\Backup;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Lock\LockFactory;

/** Started by BackupSchedule in the worker, the only container with the key and all volumes. */
#[AsCommand(name: self::NAME, description: 'Upload the backup of the day, when it is due.', hidden: true)]
final class BackupCommand extends Command
{
    public const string NAME = 'app:backup';
    /** The status file already has the error. */
    public const int REPORTED = 10;

    private const int KEEP_DAYS = 14;
    private const int KEEP_AT_LEAST = 3;
    /** Other objects in the bucket are never touched. */
    private const string NAME_PATTERN = '/^personal-finance-(\d{4}-\d{2}-\d{2})T\d{6}Z\.tar\.gz$/D';

    public function __construct(
        private readonly BackupArchive $archive,
        private readonly BackupStatus $status,
        // Lazy, because creating the client already reads the key.
        #[AutowireServiceClosure('backups.storage')] private readonly \Closure $openStorage,
        private readonly LockFactory $locks,
        #[Autowire('%env(BACKUP_STORAGE)%')] private readonly string $source,
        #[Autowire('%backup_key_file%')] private readonly string $keyFile,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $lock = $this->locks->createLock(self::NAME);
        if (!$lock->acquire() || !$this->status->isDue()) {
            return self::SUCCESS;
        }
        $step = 'Creating the archive';
        try {
            if ('backups.gcloud' === $this->source && (!is_readable($this->keyFile) || !filesize($this->keyFile))) {
                throw new BackupException('The key file is missing, empty or not readable for user 1000. Check BACKUP_KEY_FILE.');
            }
            $name = 'personal-finance-'.gmdate('Y-m-d\THis\Z').'.tar.gz';
            $file = $this->archive->create();
            $step = 'Uploading';
            $storage = ($this->openStorage)();
            self::upload($storage, $file, $name);
            $this->status->succeeded($name, (int) filesize($file));
            $step = 'Today\'s backup is safe, but deleting old ones';
            foreach (self::expired(self::names($storage)) as $old) {
                $storage->delete($old);
            }
        } catch (BackupException $error) {
            $this->status->failed($error->getMessage());

            return self::REPORTED;
        } catch (\Throwable $error) {
            // Never the message: for an upload it can contain an address that lets anyone continue it.
            while (null !== $error->getPrevious()) {
                $error = $error->getPrevious();
            }
            $this->status->failed(\sprintf('%s failed (%s, code %s).', $step, new \ReflectionClass($error)->getShortName(), $error->getCode()));

            return self::REPORTED;
        } finally {
            $this->archive->clean();
        }

        return self::SUCCESS;
    }

    private static function upload(FilesystemOperator $storage, string $file, string $name): void
    {
        $stream = fopen($file, 'rb');
        if (false === $stream) {
            throw new BackupException('The finished archive could not be opened.');
        }
        try {
            $storage->writeStream($name, $stream);
        } finally {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }
        if ($storage->fileSize($name) !== filesize($file) || $storage->checksum($name) !== md5_file($file)) {
            $storage->delete($name);
            throw new BackupException('The uploaded archive differs from the local one and was deleted.');
        }
    }

    /** @return list<string> */
    private static function names(FilesystemOperator $storage): array
    {
        return array_values($storage->listContents('')
            ->filter(static fn (StorageAttributes $object): bool => $object->isFile() && 1 === preg_match(self::NAME_PATTERN, $object->path()))
            ->map(static fn (StorageAttributes $object): string => $object->path())
            ->toArray());
    }

    /**
     * Keeps the newest archive of each of the last days that have one, however long ago these days are.
     *
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function expired(array $names): array
    {
        rsort($names);
        $days = [];
        foreach ($names as $name) {
            $days[preg_replace(self::NAME_PATTERN, '$1', $name)] ??= $name;
        }
        $keep = \array_slice(array_values($days), 0, self::KEEP_DAYS);
        $rest = array_values(array_diff($names, $keep));

        return \array_slice($rest, max(0, self::KEEP_AT_LEAST - \count($keep)));
    }
}
