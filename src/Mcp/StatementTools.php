<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\User;
use App\Finance\Entity\Statement;
use App\Import\ImportException;
use App\Import\StatementFormat;
use App\Import\StatementUpload;
use App\Repository\SourceRepository;
use App\Repository\StatementRepository;
use App\Repository\TransactionRepository;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class StatementTools
{
    private const string INBOX = '/statement-inbox';
    private const int LIMIT = 50;

    /** @var list<array{Statement, User}> */
    private array $pending = [];

    public function __construct(private readonly Security $security, private readonly StatementUpload $uploads, private readonly SourceRepository $sources, private readonly StatementRepository $statements, private readonly TransactionRepository $transactions)
    {
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'list_files', description: 'List supported CSV, XLSX and PDF filenames in the read-only inbox, 50 per page.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function files(#[Schema(minimum: 0)] int $offset = 0): array
    {
        $files = [];
        $names = scandir(self::INBOX);
        if (false === $names) {
            throw new ToolCallException('Check the statement inbox mount.');
        }
        foreach ($names as $name) {
            if (null === $this->path($name)) {
                continue;
            }
            if ($offset-- > 0) {
                continue;
            }
            if (self::LIMIT === \count($files)) {
                return ['files' => $files, 'truncated' => true];
            }
            $files[] = $name;
        }

        return ['files' => $files, 'truncated' => false];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'list_statements', description: 'Check status by statementId or list latest statements, 50 per page.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function statements(?int $statementId = null, #[Schema(minimum: 0)] int $offset = 0): array
    {
        $rows = null === $statementId ? $this->statements->query()->orderBy('record.id', 'DESC')->setFirstResult($offset)->setMaxResults(self::LIMIT + 1)->getQuery()->getResult() : [$this->statement($statementId)];

        return ['statements' => array_map($this->summary(...), \array_slice($rows, 0, self::LIMIT)), 'truncated' => \count($rows) > self::LIMIT];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'upload_statement', description: 'With owner consent, copy a listed file (max 10 MiB) and queue processing. PDF page images go to the local model if configured, otherwise the entire PDF goes to the connected ChatGPT account; CSV/XLSX row samples and transaction details from all formats go to the configured Jev provider. Returns queued; check list_statements for dispatch failures and progress.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false))]
    public function upload(string $filename, int $sourceId, bool $providerConsent): array
    {
        if (!$providerConsent) {
            throw new ToolCallException('providerConsent: ask the owner before sending data to providers.');
        }
        $path = $this->path($filename) ?? throw new ToolCallException('filename: choose a file from list_files.');
        $source = $this->sources->find($sourceId) ?? throw new ToolCallException('sourceId: select an existing source.');
        try {
            $owner = $this->owner();
            $statement = $this->uploads->upload($owner, $source, new UploadedFile($path, $filename, test: true), dispatch: false);
            $this->pending[] = [$statement, $owner];

            return $this->summary($statement);
        } catch (ImportException $e) {
            throw new ToolCallException($e->getMessage());
        }
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'retry_statement', description: 'Retry a failed or stalled running import without transactions. Same provider disclosure and consent as upload. Returns queued; check list_statements for dispatch failures and progress.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false))]
    public function retry(int $statementId, bool $providerConsent): array
    {
        if (!$providerConsent) {
            throw new ToolCallException('providerConsent: ask the owner before retrying provider processing.');
        }
        $statement = $this->statement($statementId);
        try {
            $owner = $this->owner();
            if (!$this->uploads->retry($owner, $statement, dispatch: false)) {
                throw new ToolCallException('statementId: only failed or running imports without transactions can retry.');
            }
        } catch (ImportException $e) {
            throw new ToolCallException($e->getMessage());
        }

        $this->pending[] = [$statement, $owner];

        return $this->summary($statement);
    }

    // Run broker I/O outside the SDK tool Fiber: both the SDK and Amp resume the current Fiber.
    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function dispatchPending(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as [$statement, $owner]) {
            $this->uploads->dispatch($statement, $owner);
        }
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'approve_statement', description: 'After owner confirmation, validate and approve all remaining drafts together.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    public function approve(int $statementId): array
    {
        $statement = $this->statement($statementId);
        $drafts = $this->transactions->draftsForStatement($statement);
        try {
            $errors = $this->uploads->approve($statement, $drafts);
        } catch (ImportException $e) {
            throw new ToolCallException('statementId: '.$e->getMessage());
        }

        return ['statementId' => $statementId, 'approved' => [] === $errors ? \count($drafts) : 0, 'errors' => \array_slice($errors, 0, self::LIMIT), 'truncated' => \count($errors) > self::LIMIT];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'delete_statement', description: 'Delete an inactive statement, its private copy and all its drafts and approved transactions. Leaves inbox file intact.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    public function delete(int $statementId): array
    {
        try {
            $warning = $this->uploads->delete($this->statement($statementId));
        } catch (ImportException $e) {
            throw new ToolCallException('statementId: '.$e->getMessage());
        }

        return ['deleted' => $statementId, 'warning' => $warning];
    }

    private function path(string $name): ?string
    {
        if (str_contains($name, "\0") || basename($name) !== $name || str_contains($name, '\\') || null === StatementFormat::tryFrom(strtolower(pathinfo($name, \PATHINFO_EXTENSION)))) {
            return null;
        }
        $path = self::INBOX.'/'.$name;

        return realpath($path) === $path && !is_link($path) && is_file($path) && is_readable($path) ? $path : null;
    }

    private function statement(int $id): Statement
    {
        return $this->statements->find($id) ?? throw new ToolCallException('statementId: select an existing statement.');
    }

    private function owner(): User
    {
        $owner = $this->security->getUser();

        return $owner instanceof User ? $owner : throw new ToolCallException('Authenticate as the finance owner.');
    }

    /** @return array<string,mixed> */
    private function summary(Statement $statement): array
    {
        return ['id' => $statement->getId(), 'filename' => $statement->originalFilename, 'sourceId' => $statement->source->getId(), 'status' => $statement->processingStatus->value, 'error' => $statement->processingError];
    }
}
