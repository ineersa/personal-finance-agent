<?php

declare(strict_types=1);

namespace App\Import;

use Amp\Process\Process;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Component\Filesystem\Filesystem;

final readonly class PdfPages
{
    public function __construct(private Filesystem $files)
    {
    }

    /** @return non-empty-list<Image> */
    public function render(#[\SensitiveParameter] string $pdf): array
    {
        $directory = sys_get_temp_dir().'/statement-'.bin2hex(random_bytes(16));
        $this->files->mkdir($directory, 0700);
        try {
            // Amp yields to other handlers while Poppler renders. Never forward PDF diagnostics.
            $process = Process::start(['pdftoppm', '-q', '-jpeg', '-r', '150', '-', $directory.'/page']);
            $process->getStdin()->write($pdf);
            $process->getStdin()->end();
            if (0 !== $process->join()) {
                throw new ImportException('Could not render PDF pages.');
            }
            $paths = glob($directory.'/page-*.jpg');
            if (!$paths) {
                throw new ImportException('No PDF pages rendered.');
            }
            natsort($paths);
            $images = [];
            foreach ($paths as $path) {
                $images[] = new Image($this->files->readFile($path), 'image/jpeg');
            }

            return $images;
        } finally {
            $this->files->remove($directory);
        }
    }
}
