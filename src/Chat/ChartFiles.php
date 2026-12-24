<?php

declare(strict_types=1);

namespace App\Chat;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/** Private charts and PDF reports of the conversations, not a public artifact store. */
final readonly class ChartFiles
{
    public const string OUTPUT_DIRECTORY = '/chart-output';
    public const int MAX_BYTES = 2097152;
    /** In Hatfield's volume, which the web container mounts read-only. Commands of the model write here. */
    public const string REPORT_DIRECTORY = '/hatfield/project/reports';
    private const int MAX_REPORT_BYTES = 20 * 1024 * 1024;
    private const string PDF = 'application/pdf';
    private const string HTML_CSP = "sandbox allow-scripts; default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data:; connect-src 'none'; object-src 'none'; frame-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'";

    // Trusted presentation only. Unovis owns responsive rendering and all chart data/scripts.
    private const string PRESENTATION = <<<'HTML'
        <style>
        :root[data-theme="dark"] { --uv-bg: #19191b; --uv-fg: #ededee; --uv-muted: #a2a2aa; --uv-border: #353539; }
        html, body { block-size: 100%; color-scheme: dark; }
        body { padding: 1.25rem; }
        .uv-root { block-size: 100%; gap: 1rem; }
        .uv-title { display: none; }
        .uv-chart { flex: 1; aspect-ratio: auto; min-block-size: 0; }
        </style>
        HTML;

    public function __construct(#[Target('charts.storage')] private FilesystemOperator $storage)
    {
    }

    public function outputPath(): string
    {
        return self::OUTPUT_DIRECTORY.'/'.Uuid::v4()->toRfc4122().'.html';
    }

    public function retain(string $directory, string $path): string
    {
        $html = self::read(self::OUTPUT_DIRECTORY, $path, self::MAX_BYTES);

        return $this->write($directory, str_replace('</head>', self::PRESENTATION.'</head>', $html), '.html');
    }

    /** @return array{file: string, bytes: int} */
    public function retainReport(string $directory, string $path): array
    {
        $pdf = self::read(self::REPORT_DIRECTORY, $path, self::MAX_REPORT_BYTES);
        // The bytes that are kept, because the file can change at any time. A PDF that is still being written has no end.
        if (self::PDF !== (new \finfo(\FILEINFO_MIME_TYPE))->buffer($pdf) || !str_contains(substr($pdf, -1024), '%%EOF')) {
            throw new \DomainException('The file is not a complete PDF.');
        }

        return ['file' => $this->write($directory, $pdf, '.pdf'), 'bytes' => \strlen($pdf)];
    }

    public function response(string $directory, string $file): StreamedResponse
    {
        return $this->stream($directory, $file, ['Content-Type' => 'text/html; charset=UTF-8', 'Content-Disposition' => HeaderUtils::DISPOSITION_INLINE, 'Content-Security-Policy' => self::HTML_CSP]);
    }

    /** The link in the page names the file. */
    public function download(string $directory, string $file): StreamedResponse
    {
        return $this->stream($directory, $file, ['Content-Type' => self::PDF, 'Content-Disposition' => HeaderUtils::DISPOSITION_ATTACHMENT]);
    }

    /** @param list<string> $files */
    public function remove(string $directory, array $files): void
    {
        foreach ($files as $file) {
            $this->storage->delete($directory.'/'.basename($file));
        }
    }

    public function reset(): void
    {
        $this->storage->deleteDirectory('');
    }

    private static function read(string $folder, string $path, int $maxBytes): string
    {
        $stream = !str_contains($path, "\0") && $folder === \dirname($path) && is_file($path) ? fopen($path, 'rb') : false;
        // Commands can put a link in place of the file or its folder at any time: check the file that is open, without PHP's caches.
        clearstatcache(true);
        if (false === $stream || realpath($path) !== $path || \array_slice((array) fstat($stream), 0, 2) !== \array_slice((array) lstat($path), 0, 2)) {
            throw new \DomainException('No such file in '.$folder.'.');
        }
        $content = stream_get_contents($stream, $maxBytes + 1);
        fclose($stream);
        if (false === $content || '' === $content || \strlen($content) > $maxBytes) {
            throw new \DomainException('The file is empty or larger than '.intdiv($maxBytes, 1024 * 1024).' MB.');
        }

        return $content;
    }

    private function write(string $directory, string $content, string $extension): string
    {
        $filename = Uuid::v4()->toRfc4122().$extension;
        try {
            $this->storage->write($directory.'/'.$filename, $content);
        } catch (\Throwable $error) {
            $this->storage->delete($directory.'/'.$filename);
            throw $error;
        }

        return $filename;
    }

    /** @param array<string, string> $headers */
    private function stream(string $directory, string $file, array $headers): StreamedResponse
    {
        try {
            $stream = $this->storage->readStream($directory.'/'.$file);
        } catch (UnableToReadFile) {
            throw new NotFoundHttpException('File unavailable.');
        }

        return new StreamedResponse(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ] + $headers);
    }
}
