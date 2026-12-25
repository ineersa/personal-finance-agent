<?php

declare(strict_types=1);

namespace App\Chat;

use App\Import\StatementFormat;
use App\Import\StatementUpload;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\Image;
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
    /** The limits of view_image: Hatfield's defaults, and the height from docker/hatfield/settings.yaml. */
    public const int IMAGE_BYTES = 10485760;
    public const int IMAGE_WIDTH = 4096;
    public const int IMAGE_HEIGHT = 4096;

    private const string STATEMENT = '[File #%d: %s — a statement, import it with upload_statement]';
    private const string STATEMENT_PATTERN = '~\[File #\d+: '.self::DIRECTORY.'/[0-9a-f-]{36}/file-\d+/([^/\]\s]+) — a statement, import it with upload_statement\]~u';
    private const array IMAGE_EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    /** The same texts as in Hatfield's terminal. */
    private const string IMAGE_PLACEHOLDER = '[Image #%d]';
    private const string IMAGE = '[Image #%d: %s — inspect this file with the view_image tool]';
    private const string IMAGE_PATTERN = '~\[Image #(\d+): '.self::DIRECTORY.'/[0-9a-f-]{36}/(pasted-image-\1\.[a-z]+) — inspect this file with the view_image tool\]~u';
    /** Not in the terminal. Without it the local model often answers from earlier figures of the chat (ADR 0041). */
    private const string IMAGE_NOTE = 'You cannot see a picture in this message, only its path. Open every picture with view_image before you do anything else.';
    /** File systems allow 255. */
    private const int NAME_BYTES = 200;

    public function __construct(private ValidatorInterface $validator, private Filesystem $filesystem)
    {
    }

    /**
     * Saves the files in the chat's folder.
     *
     * @param array<UploadedFile> $files
     * @param array<UploadedFile> $images by the number in their placeholder; one without a placeholder is left out
     *
     * @return string the text for Hatfield, with a reference to each file
     *
     * @throws \DomainException with a message for the user when a file is refused; nothing is saved then
     */
    public function save(string $chatId, string $text, array $files, array $images): string
    {
        $images = array_filter($images, static fn (int|string $number): bool => \is_int($number) && str_contains($text, \sprintf(self::IMAGE_PLACEHOLDER, $number)), \ARRAY_FILTER_USE_KEY);
        if (\count($files) + \count($images) > self::MAX_FILES) {
            throw new \DomainException('Attach at most '.self::MAX_FILES.' files to a message.');
        }
        foreach ($files as $file) {
            foreach ($this->validator->validate($file, new File(maxSize: StatementUpload::MAX_INPUT_BYTES, extensions: StatementFormat::extensions(), mimeTypesMessage: 'The content does not match the file type.')) as $violation) {
                throw new \DomainException(self::name($file).': '.$violation->getMessage());
            }
        }
        $directory = self::DIRECTORY.'/'.$chatId;
        foreach ($images as $number => $image) {
            $placeholder = \sprintf(self::IMAGE_PLACEHOLDER, $number);
            foreach ($this->validator->validate($image, new Image(maxSize: self::IMAGE_BYTES, mimeTypes: array_keys(self::IMAGE_EXTENSIONS), maxWidth: self::IMAGE_WIDTH, maxHeight: self::IMAGE_HEIGHT, mimeTypesMessage: 'Only JPEG, PNG, GIF and WebP images can be added.')) as $violation) {
                throw new \DomainException($placeholder.': '.$violation->getMessage());
            }
            if (\in_array($number, self::imageNumbers($chatId), true)) {
                throw new \DomainException('This chat already has an '.trim($placeholder, '[]').'. Copy your text, reload the page and add the image again.');
            }
        }
        foreach ($images as $number => $image) {
            $path = $image->move($directory, 'pasted-image-'.$number.'.'.self::IMAGE_EXTENSIONS[$image->getMimeType()])->getPathname();
            $text = str_replace(\sprintf(self::IMAGE_PLACEHOLDER, $number), \sprintf(self::IMAGE, $number, $path), $text);
        }
        $saved = glob($directory.'/file-*');
        $number = false === $saved ? 0 : \count($saved);
        $references = [];
        foreach ($files as $file) {
            // A folder for each file keeps its name, which the statement gets too.
            $path = $file->move($directory.'/file-'.++$number, self::name($file))->getPathname();
            $references[] = \sprintf(self::STATEMENT, $number, $path);
        }

        // The note comes last, where the model reads it right before it answers.
        return trim($text."\n\n".implode("\n", $references)).([] === $images ? '' : "\n\n".self::IMAGE_NOTE);
    }

    /** @return array{text: string, files: list<string>, images: array<int, string>} what the user wrote, the names of the files, and the image files by number */
    #[AsTwigFilter('split_attachments')]
    public static function split(string $text): array
    {
        preg_match_all(self::STATEMENT_PATTERN, $text, $matches);
        preg_match_all(self::IMAGE_PATTERN, $text, $images);

        return ['text' => trim(self::plain((string) preg_replace(self::STATEMENT_PATTERN, '', $text))), 'files' => $matches[1], 'images' => array_combine($images[1], $images[2])];
    }

    /** The message with names instead of references, for the chat's title and the search. */
    public static function plain(string $text): string
    {
        return (string) preg_replace([self::STATEMENT_PATTERN, self::IMAGE_PATTERN], ['$1', '[Image #$1]'], str_replace("\n\n".self::IMAGE_NOTE, '', $text));
    }

    public function nextImage(string $chatId): int
    {
        return max([0, ...self::imageNumbers($chatId)]) + 1;
    }

    /** The type was checked when the image was saved, and only the app can write it. */
    public function image(string $chatId, string $file): BinaryFileResponse
    {
        $path = self::DIRECTORY.'/'.$chatId.'/'.$file;
        $type = array_search(pathinfo($file, \PATHINFO_EXTENSION), self::IMAGE_EXTENSIONS, true);
        if (false === $type || !is_file($path)) {
            throw new NotFoundHttpException('Image unavailable.');
        }

        return new BinaryFileResponse($path, headers: [
            'Content-Type' => $type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], public: false, contentDisposition: ResponseHeaderBag::DISPOSITION_INLINE);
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

    /** @return list<int> */
    private static function imageNumbers(string $chatId): array
    {
        $saved = glob(self::DIRECTORY.'/'.$chatId.'/pasted-image-*');

        return array_map(static fn (string $path): int => (int) substr(basename($path), \strlen('pasted-image-')), false === $saved ? [] : $saved);
    }

    /** The browser's name is untrusted. It becomes a part of a path and of the text, and the model uses it in commands. */
    private static function name(UploadedFile $file): string
    {
        $name = mb_scrub($file->getClientOriginalName());
        $stem = trim((string) preg_replace('/[^\p{L}\p{M}\p{N}._-]+/u', '_', pathinfo($name, \PATHINFO_FILENAME)), '._-');

        return ('' === $stem ? 'file' : mb_strcut($stem, 0, self::NAME_BYTES)).'.'.preg_replace('/[^a-z0-9]+/', '', strtolower(pathinfo($name, \PATHINFO_EXTENSION)));
    }
}
