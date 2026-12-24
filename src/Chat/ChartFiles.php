<?php

declare(strict_types=1);

namespace App\Chat;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/** Private retained chart documents and historical images, not a public artifact store. */
final readonly class ChartFiles
{
    public const string ROUTE = 'app_chat_chart';
    public const string OUTPUT_DIRECTORY = '/chart-output';
    public const int MAX_BYTES = 2097152;
    public const string HTML_CSP = "sandbox allow-scripts; default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data:; connect-src 'none'; object-src 'none'; frame-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'";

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

    public function retain(string $conversation, string $path): string
    {
        if (is_link($path) || !is_file($path) || self::OUTPUT_DIRECTORY !== \dirname($path) || realpath($path) !== $path) {
            throw new \DomainException('The chart document is unavailable.');
        }
        $stream = fopen($path, 'rb');
        if (false === $stream) {
            throw new \RuntimeException('Cannot open chart document.');
        }
        try {
            $html = stream_get_contents($stream, self::MAX_BYTES + 1);
            if (false === $html || '' === $html || \strlen($html) > self::MAX_BYTES) {
                throw new \DomainException('The chart document exceeds its resource limit.');
            }
            $html = str_replace('</head>', self::PRESENTATION.'</head>', $html);
            $filename = Uuid::v4()->toRfc4122().'.html';
            try {
                $this->storage->write($conversation.'/'.$filename, $html);
            } catch (\Throwable $error) {
                $this->storage->delete($conversation.'/'.$filename);
                throw $error;
            }

            return $filename;
        } finally {
            fclose($stream);
        }
    }

    public function response(string $conversation, string $file): StreamedResponse
    {
        try {
            $stream = $this->storage->readStream($conversation.'/'.$file);
        } catch (UnableToReadFile) {
            throw new NotFoundHttpException('Chart unavailable.');
        }

        return new StreamedResponse(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => str_ends_with($file, '.html') ? 'text/html; charset=UTF-8' : (str_ends_with($file, '.png') ? 'image/png' : 'image/jpeg'),
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => str_ends_with($file, '.html') ? self::HTML_CSP : "default-src 'none'; sandbox",
        ]);
    }

    /** @param list<string> $files */
    public function remove(string $directory, array $files): void
    {
        foreach ($files as $file) {
            $this->storage->delete($directory.'/'.basename($file));
        }
    }

    public function removeConversation(string $conversation): void
    {
        $this->storage->deleteDirectory($conversation);
    }

    public function reset(): void
    {
        $this->storage->deleteDirectory('');
    }
}
