<?php

declare(strict_types=1);

namespace App\Backup;

use App\Chat\Attachments;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

/**
 * Builds and checks one archive. Its folders are named after the volumes they are restored to.
 *
 * Only what is listed here gets in. Hatfield's session queue (messenger-queue.sqlite) holds the owner's access token,
 * and the private volume holds credentials.
 */
final readonly class BackupArchive
{
    private const string MANIFEST = 'manifest.json';
    private const string CENTRAL = 'app_data/app.db';
    private const string HATFIELD = '/hatfield/';
    private const string HATFIELD_STATE = 'project/.hatfield/state.sqlite';
    private const string HATFIELD_SESSIONS = 'project/.hatfield/sessions';
    /** What the owner told the assistant to remember, and its settings. */
    private const array HATFIELD_FILES = ['project/AGENTS.md', 'home/.hatfield/settings.yaml'];
    /** Hatfield creates its other session files again. */
    private const string HATFIELD_SESSION_FILES = '~^\d+/(events\.jsonl$|runtime/tool-attachments/)~';
    private const string EVENTS = 'events.jsonl';
    private const string DATABASES = '~\.(db|sqlite)$~D';
    /** SQLITE_CANTOPEN */
    private const int CANNOT_OPEN = 14;

    private string $directory;

    public function __construct(
        private Filesystem $files,
        #[Autowire(service: 'doctrine.dbal.default_connection')] private Connection $central,
        #[Autowire('%statement_storage_directory%')] private string $statements,
        #[Autowire('%chart_storage_directory%')] private string $charts,
        #[Autowire('%env(APP_VERSION)%')] private string $version,
    ) {
        $this->directory = sys_get_temp_dir().'/finance-backup';
    }

    /** @return string the path of the checked archive, until clean() */
    public function create(): string
    {
        umask(0o077);
        // A killed run leaves its files.
        $this->clean();
        $stage = $this->directory.'/stage';
        $this->files->mkdir($stage);

        // The databases first: every file they name is then copied later.
        $central = $this->central->getParams()['path'] ?? throw new BackupException('The central database is not a file.');
        $this->copyDatabase($central, $stage.'/'.self::CENTRAL);
        foreach (new Finder()->files()->in(\dirname($central))->path('~^tenants/\d+\.db$~D') as $tenant) {
            $this->copyDatabase($tenant->getPathname(), $stage.'/app_data/'.$tenant->getRelativePathname());
        }
        if (is_file(self::HATFIELD.self::HATFIELD_STATE)) {
            $this->copyDatabase(self::HATFIELD.self::HATFIELD_STATE, $stage.'/hatfield_data/'.self::HATFIELD_STATE);
        }

        $this->copyFolder($this->statements, $stage.'/app_data/statements');
        $this->copyFolder($this->charts, $stage.'/app_charts');
        $this->copyFolder(Attachments::DIRECTORY, $stage.'/chat_files');
        $this->copyFolder(self::HATFIELD.self::HATFIELD_SESSIONS, $stage.'/hatfield_data/'.self::HATFIELD_SESSIONS, self::HATFIELD_SESSION_FILES);
        foreach (self::HATFIELD_FILES as $file) {
            $this->copyFile(self::HATFIELD.$file, $stage.'/hatfield_data/'.$file);
        }

        $this->files->dumpFile($stage.'/'.self::MANIFEST, json_encode([
            'version' => $this->version,
            'created_at' => gmdate(\DATE_ATOM),
            'files' => self::describe($stage),
        ], \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));

        $archive = $this->directory.'/backup.tar.gz';
        new Process(['tar', '--create', '--gzip', '--file', $archive, '--directory', $stage, '.'], timeout: null)->mustRun();
        $this->files->remove($stage);
        $this->check($archive);

        return $archive;
    }

    public function clean(): void
    {
        $this->files->remove($this->directory);
    }

    private function check(string $archive): void
    {
        $directory = $this->directory.'/check';
        $this->files->mkdir($directory);
        new Process(['tar', '--extract', '--gzip', '--file', $archive, '--directory', $directory], timeout: null)->mustRun();
        $manifest = json_decode($this->files->readFile($directory.'/'.self::MANIFEST), true, flags: \JSON_THROW_ON_ERROR);
        $this->files->remove($directory.'/'.self::MANIFEST);
        if (self::describe($directory) !== $manifest['files']) {
            throw new BackupException('The archive does not match its manifest.');
        }
        foreach ($manifest['files'] as ['path' => $path]) {
            if (1 === preg_match(self::DATABASES, $path) && 'ok' !== self::open($directory.'/'.$path)->querySingle('PRAGMA integrity_check')) {
                throw new BackupException(\sprintf('The copy of the database %s is damaged.', $path));
            }
        }
        if (0 === self::open($directory.'/'.self::CENTRAL)->querySingle('SELECT COUNT(*) FROM user')) {
            throw new BackupException('The central database has no user.');
        }
        $this->files->remove($directory);
    }

    /** @return list<array{path: string, bytes: int, sha256: string}> */
    private static function describe(string $directory): array
    {
        $files = [];
        foreach (new Finder()->files()->ignoreDotFiles(false)->ignoreVCS(false)->in($directory)->sortByName() as $file) {
            $files[] = ['path' => $file->getRelativePathname(), 'bytes' => $file->getSize(), 'sha256' => (string) hash_file('sha256', $file->getPathname())];
        }

        return $files;
    }

    /** VACUUM INTO reads one consistent state while others write, and leaves deleted content behind. */
    private function copyDatabase(string $source, string $target): void
    {
        self::refuseLink($source);
        $this->files->mkdir(\dirname($target));
        try {
            self::vacuum($source, $target);
        } catch (\SQLite3Exception $error) {
            if (self::CANNOT_OPEN !== $error->getCode()) {
                throw $error;
            }
            // SQLite cannot open Hatfield's database on the read-only mount while Hatfield itself has it closed. Then nobody writes to it.
            $copy = $this->directory.'/copy.sqlite';
            $this->copyFile($source, $copy);
            $this->copyFile($source.'-wal', $copy.'-wal');
            self::vacuum($copy, $target);
        }
    }

    private static function vacuum(string $source, string $target): void
    {
        $database = self::open($source);
        $database->exec('VACUUM INTO '."'".\SQLite3::escapeString($target)."'");
        $database->close();
    }

    private static function open(string $path): \SQLite3
    {
        $database = new \SQLite3($path, \SQLITE3_OPEN_READONLY);
        $database->enableExceptions(true);

        return $database;
    }

    private function copyFolder(string $source, string $target, string $pattern = '~.~'): void
    {
        if (!is_dir($source)) {
            return;
        }
        foreach (new Finder()->files()->ignoreDotFiles(false)->ignoreVCS(false)->in($source)->path($pattern) as $file) {
            $this->copyFile($file->getPathname(), $target.'/'.$file->getRelativePathname());
        }
    }

    /** Skips a file that is gone, such as one of a chat that was just deleted. */
    private function copyFile(string $source, string $target): void
    {
        if (!is_file($source)) {
            return;
        }
        self::refuseLink($source);
        $this->files->mkdir(\dirname($target));
        if (!@copy($source, $target)) {
            if (is_file($source)) {
                throw new BackupException('A file could not be copied. Is the disk full?');
            }
            $this->files->remove($target);

            return;
        }
        if (self::EVENTS === basename($target)) {
            self::cutIncompleteLine($target);
        }
    }

    /** Commands of the model write Hatfield's folder. A link there could bring the key file into the archive. */
    private static function refuseLink(string $path): void
    {
        if (realpath($path) !== $path) {
            throw new BackupException('A symbolic link among the files stopped the backup.');
        }
    }

    /** Hatfield refuses a conversation whose last record is incomplete, and it may be writing one now. */
    private static function cutIncompleteLine(string $path): void
    {
        $file = new \SplFileObject($path, 'r+b');
        $end = $file->getSize();
        while ($end > 0 && 0 === $file->fseek($end - 1) && "\n" !== $file->fgetc()) {
            --$end;
        }
        $file->ftruncate($end);
    }
}
