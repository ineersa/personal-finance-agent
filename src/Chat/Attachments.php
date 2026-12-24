<?php

declare(strict_types=1);

namespace App\Chat;

use App\Import\StatementFormat;
use App\Import\StatementUpload;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Twig\Attribute\AsTwigFilter;

/**
 * Files that the user sends with a message. Hatfield gets text only, so each file becomes a reference in the text, as in
 * Hatfield's terminal. The conversation is stored by Hatfield with these references; nothing else remembers the files.
 */
final readonly class Attachments
{
    /** The app writes this volume, one folder per chat; Hatfield mounts it read-only at the same path. */
    public const string DIRECTORY = '/chat-files';
    /** All kinds together. PHP's post_max_size leaves room for these (docker/frankenphp/uploads.ini). */
    public const int MAX_FILES = 10;

    private const string STATEMENT = '[File #%d: %s — a statement, import it with upload_statement]';
    private const string STATEMENT_PATTERN = '~\[File #\d+: '.self::DIRECTORY.'/[0-9a-f-]{36}/file-\d+/([^/\]\s]+) — a statement, import it with upload_statement\]~u';
    /** File systems allow 255. */
    private const int NAME_BYTES = 200;

    public function __construct(private ValidatorInterface $validator, private Filesystem $filesystem)
    {
    }

    /**
     * Saves the files in the chat's folder.
     *
     * @param array<UploadedFile> $files
     *
     * @return string the text for Hatfield, with a reference to each file
     *
     * @throws \DomainException with a message for the user when a file is refused; nothing is saved then
     */
    public function save(string $chatId, string $text, array $files): string
    {
        if (\count($files) > self::MAX_FILES) {
            throw new \DomainException('Attach at most '.self::MAX_FILES.' files to a message.');
        }
        foreach ($files as $file) {
            foreach ($this->validator->validate($file, new File(maxSize: StatementUpload::MAX_INPUT_BYTES, extensions: StatementFormat::extensions(), mimeTypesMessage: 'The content does not match the file type.')) as $violation) {
                throw new \DomainException(self::name($file).': '.$violation->getMessage());
            }
        }
        $directory = self::DIRECTORY.'/'.$chatId;
        $saved = glob($directory.'/file-*');
        $number = false === $saved ? 0 : \count($saved);
        $references = [];
        foreach ($files as $file) {
            // A folder for each file keeps its name, which the statement gets too.
            $path = $file->move($directory.'/file-'.++$number, self::name($file))->getPathname();
            $references[] = \sprintf(self::STATEMENT, $number, $path);
        }

        return trim($text."\n\n".implode("\n", $references));
    }

    /** @return array{text: string, files: list<string>} what the user wrote, and the names of the files */
    #[AsTwigFilter('split_attachments')]
    public static function split(string $text): array
    {
        preg_match_all(self::STATEMENT_PATTERN, $text, $matches);

        return ['text' => trim((string) preg_replace(self::STATEMENT_PATTERN, '', $text)), 'files' => $matches[1]];
    }

    /** The message with names instead of references, for the chat's title and the search. */
    public static function plain(string $text): string
    {
        return (string) preg_replace(self::STATEMENT_PATTERN, '$1', $text);
    }

    public function remove(string $chatId): void
    {
        $this->filesystem->remove(self::DIRECTORY.'/'.$chatId);
    }

    public function reset(): void
    {
        $folders = glob(self::DIRECTORY.'/*');
        $this->filesystem->remove(false === $folders ? [] : $folders);
    }

    /** The browser's name is untrusted. It becomes a part of a path and of the text, and the model uses it in commands. */
    private static function name(UploadedFile $file): string
    {
        $name = mb_scrub($file->getClientOriginalName());
        $stem = trim((string) preg_replace('/[^\p{L}\p{M}\p{N}._-]+/u', '_', pathinfo($name, \PATHINFO_FILENAME)), '._-');

        return ('' === $stem ? 'file' : mb_strcut($stem, 0, self::NAME_BYTES)).'.'.preg_replace('/[^a-z0-9]+/', '', strtolower(pathinfo($name, \PATHINFO_EXTENSION)));
    }
}
