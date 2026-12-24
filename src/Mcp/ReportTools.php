<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Chat\ChartFiles;
use App\Entity\User;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;

final readonly class ReportTools
{
    public const string NAME = 'share_report';
    public const string FILE = 'report';
    public const string TITLE = 'title';
    public const string BYTES = 'bytes';

    public function __construct(private Security $security, private ChartFiles $files)
    {
    }

    /** @return array{report: string, title: string, bytes: int} */
    #[McpTool(name: self::NAME, description: 'Give the owner a finished PDF: the chat shows it with a download button. path is a file in '.ChartFiles::REPORT_DIRECTORY.' (max 20 MB). The owner keeps a copy, so share a corrected report again.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false))]
    public function share(string $path, string $title): array
    {
        $owner = $this->security->getUser();
        if (!$owner instanceof User) {
            throw new ToolCallException('Authenticate as the finance owner.');
        }
        try {
            $report = $this->files->retainReport(ChartTools::directory($owner), $path);
        } catch (\DomainException $error) {
            throw new ToolCallException('path: '.$error->getMessage());
        }

        return [self::FILE => $report['file'], self::TITLE => $title, self::BYTES => $report['bytes']];
    }
}
