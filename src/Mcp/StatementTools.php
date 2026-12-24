<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Chat\Attachments;
use App\Entity\User;
use App\Enum\ProcessingStatus;
use App\Finance\Entity\Statement;
use App\Import\ImportException;
use App\Import\StatementFormat;
use App\Import\StatementUpload;
use App\Repository\HatfieldChatRepository;
use App\Repository\SourceRepository;
use App\Repository\StatementRepository;
use App\Repository\TransactionRepository;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\Notification\ProgressNotification;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\RequestContext;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class StatementTools
{
    private const string INBOX = '/statement-inbox';
    private const int LIMIT = 50;
    /** The tool answers before the client stops waiting (Hatfield::MCP_TIMEOUT_MS). */
    private const int WAIT_SECONDS = 570;
    private const int POLLS_PER_SECOND = 4;

    /** @var list<array{Statement, User}> */
    private array $pending = [];

    public function __construct(private readonly Security $security, private readonly StatementUpload $uploads, private readonly SourceRepository $sources, private readonly StatementRepository $statements, private readonly TransactionRepository $transactions, private readonly HatfieldChatRepository $chats)
    {
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'list_files', description: 'List CSV, XLSX and PDF files in the read-only inbox, 50 per page, and tell what needs importing; no other tool is needed for that. Each file is new or has its statements with status, draft and approved counts, matched by content. Set notImported for only new files and failed imports; retry a failed one with retry_statement.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function files(#[Schema(minimum: 0)] int $offset = 0, bool $notImported = false): array
    {
        $names = scandir(self::INBOX);
        if (false === $names) {
            throw new ToolCallException('Check the statement inbox mount.');
        }
        $paths = array_filter(array_map($this->path(...), $names), static fn (?string $path): bool => null !== $path);
        if (!$notImported) {
            $paths = \array_slice($paths, $offset, self::LIMIT + 1);
        }
        $hashes = array_map(static fn (string $path): string => (string) hash_file('sha256', $path), $paths);
        $statements = $this->statements->summariesByHash(array_values(array_unique($hashes)));
        $files = [];
        foreach ($paths as $key => $path) {
            $matches = $statements[$hashes[$key]] ?? [];
            if ($notImported && [] !== array_filter($matches, static fn (array $match): bool => ProcessingStatus::Failed !== $match['status'])) {
                continue;
            }
            $files[] = ['filename' => basename($path), 'new' => [] === $matches, 'statements' => $matches];
        }
        if ($notImported) {
            $files = \array_slice($files, $offset, self::LIMIT + 1);
        }

        return ['files' => \array_slice($files, 0, self::LIMIT), 'truncated' => \count($files) > self::LIMIT];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'list_statements', description: 'Check status by statementId or list latest statements, 50 per page.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function statements(?int $statementId = null, #[Schema(minimum: 0)] int $offset = 0): array
    {
        $rows = null === $statementId ? $this->statements->query()->orderBy('record.id', 'DESC')->setFirstResult($offset)->setMaxResults(self::LIMIT + 1)->getQuery()->getResult() : [$this->statement($statementId)];

        return ['statements' => array_map($this->summary(...), \array_slice($rows, 0, self::LIMIT)), 'truncated' => \count($rows) > self::LIMIT];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'upload_statement', description: 'Import a listed file, or a file attached to a chat message by its full path (max 10 MiB). The local model and the configured decision server process it. Returns when the import has completed or failed, with the number of drafts.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false))]
    public function upload(string $filename, int $sourceId, RequestContext $context): array
    {
        $path = $this->path($filename) ?? $this->attachment($filename) ?? throw new ToolCallException('filename: choose a file from list_files, or give the path of an attached file.');
        $source = $this->sources->find($sourceId) ?? throw new ToolCallException('sourceId: select an existing source.');
        $active = $this->statements->findActive($source, (string) hash_file('sha256', $path));
        if (null !== $active) {
            // The model can repeat a call that ran into a time limit while the import went on.
            return $this->wait($active, $context);
        }
        try {
            $owner = $this->owner();
            $statement = $this->uploads->upload($owner, $source, new UploadedFile($path, basename($path), test: true), dispatch: false);
        } catch (ImportException $e) {
            throw new ToolCallException($e->getMessage());
        }
        $this->pending[] = [$statement, $owner];

        return $this->wait($statement, $context);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'retry_statement', description: 'Retry a failed or stalled running import without transactions. Returns like upload_statement.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false))]
    public function retry(int $statementId, RequestContext $context): array
    {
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

        return $this->wait($statement, $context);
    }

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

    /**
     * The first progress notification makes the SDK answer with a stream, which Symfony sends after the response event:
     * the import is dispatched there, outside the SDK's tool Fiber, because both the SDK and Amp resume the current one.
     * The later ones let the client notice Stop, which it checks only when something arrives. Hatfield asks for no
     * progress, so the request's ID stands in for the token.
     *
     * @return array<string,mixed>
     */
    private function wait(Statement $statement, RequestContext $context): array
    {
        set_time_limit(self::WAIT_SECONDS + 30);
        $token = $context->getRequest()->getMeta()['progressToken'] ?? $context->getRequest()->getId();
        for ($second = 0; $second < self::WAIT_SECONDS; ++$second) {
            $context->getClientGateway()->notify(new ProgressNotification($token, $second, message: $statement->processingStatus->value));
            for ($poll = 0; $poll < self::POLLS_PER_SECOND; ++$poll) {
                $this->statements->refresh($statement);
                if (!\in_array($statement->processingStatus, [ProcessingStatus::Queued, ProcessingStatus::Running], true)) {
                    return $this->summary($statement) + ['drafts' => \count($this->transactions->draftsForStatement($statement))];
                }
                usleep(intdiv(1_000_000, self::POLLS_PER_SECOND));
            }
        }

        return $this->summary($statement);
    }

    private function path(string $name): ?string
    {
        if (str_contains($name, "\0") || basename($name) !== $name || str_contains($name, '\\') || null === StatementFormat::tryFrom(strtolower(pathinfo($name, \PATHINFO_EXTENSION)))) {
            return null;
        }
        $path = self::INBOX.'/'.$name;

        return realpath($path) === $path && !is_link($path) && is_file($path) && is_readable($path) ? $path : null;
    }

    /** A file that the owner sent with a message in one of their own chats. */
    private function attachment(string $path): ?string
    {
        if (str_contains($path, "\0") || !str_starts_with($path, Attachments::DIRECTORY.'/') || realpath($path) !== $path || !is_file($path)) {
            return null;
        }
        $chatId = explode('/', substr($path, \strlen(Attachments::DIRECTORY.'/')), 2)[0];

        return null === $this->chats->owned($this->owner(), $chatId) ? null : $path;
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
