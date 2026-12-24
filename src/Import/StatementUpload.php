<?php

declare(strict_types=1);

namespace App\Import;

use App\Entity\User;
use App\Enum\ProcessingStatus;
use App\Finance\Entity\Source;
use App\Finance\Entity\Statement;
use App\Finance\Entity\Transaction;
use App\Message\ProcessStatementMessage;
use App\Repository\StatementRepository;
use App\Storage\StatementStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class StatementUpload
{
    public const int MAX_INPUT_BYTES = 10 * 1024 * 1024;

    public function __construct(
        #[Autowire('%env(LOCAL_MODEL_NAME)%')] private string $localModel,
        private StatementStorage $storage,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private StatementRepository $statements,
        private ValidatorInterface $validator,
    ) {
    }

    public function upload(User $owner, Source $source, UploadedFile $file, bool $dispatch = true): Statement
    {
        if (null === $owner->getId() || null === $source->getId() || !$this->entityManager->contains($source) || \in_array('ROLE_ADMIN', $owner->getRoles(), true)) {
            throw new ImportException('The selected source is not available.');
        }
        if (null === $source->currency) {
            throw new ImportException('Set the source currency before uploading a statement.');
        }
        $format = StatementFormat::tryFrom(strtolower($file->getClientOriginalExtension()));
        if (!$file->isValid() || $file->getSize() <= 0 || $file->getSize() > self::MAX_INPUT_BYTES || null === $format || !\in_array($file->getMimeType(), $format->mediaTypes(), true)) {
            throw new ImportException('Upload a non-empty PDF, XLSX or CSV of at most 10 MiB.');
        }
        if (StatementFormat::Pdf === $format && '' === $this->localModel) {
            throw new ImportException('PDF statements need a local model, and none is configured. Set LOCAL_MODEL_URL and LOCAL_MODEL_NAME on the server, or upload CSV or XLSX.');
        }
        $sha256 = hash_file('sha256', $file->getPathname());
        if (false === $sha256) {
            throw new ImportException('Cannot read uploaded statement metadata.');
        }
        $this->refuseDuplicate($sha256);
        $originalFilename = $file->getClientOriginalName();
        $mediaType = $file->getMimeType();
        $byteSize = $file->getSize();
        try {
            $filename = $this->storage->store($file);
        } catch (\Throwable) {
            throw new ImportException('Statement storage failed. No processing job was created.');
        }
        $statement = new Statement($source, $filename, $originalFilename, $mediaType, $byteSize, $sha256, processingStatus: ProcessingStatus::Queued);
        try {
            // Only metadata persistence is inside Doctrine's short flush transaction.
            $this->entityManager->persist($statement);
            $this->entityManager->flush();
        } catch (\Throwable) {
            try {
                $this->storage->delete($filename);
            } catch (\Throwable) {
                throw new ImportException('Metadata persistence failed and statement cleanup requires operator attention. No processing job was created.');
            }
            throw new ImportException('Statement metadata could not be saved. Stored bytes were removed; no processing job was created.');
        }
        if ($dispatch) {
            $this->dispatch($statement, $owner);
        }

        return $statement;
    }

    public function retry(User $owner, Statement $statement, bool $dispatch = true): bool
    {
        if (\in_array('ROLE_ADMIN', $owner->getRoles(), true) || !$this->entityManager->contains($statement)) {
            throw new ImportException('The statement is not available.');
        }
        if (ProcessingStatus::Failed === $statement->processingStatus) {
            $this->refuseDuplicate($statement->sha256);
        }
        foreach ([ProcessingStatus::Failed, ProcessingStatus::Running] as $status) {
            if ($this->statements->transition($statement->getId() ?? throw new \LogicException('Statement missing.'), $statement->storedFilename, $status, ProcessingStatus::Queued, withoutTransactions: true)) {
                if ($dispatch) {
                    $this->dispatch($statement, $owner);
                }

                $this->entityManager->refresh($statement);

                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Transaction> $drafts
     *
     * @return list<array{id: ?int, field: string, message: string}>
     */
    public function approve(Statement $statement, array $drafts): array
    {
        if (ProcessingStatus::Completed !== $statement->processingStatus) {
            throw new ImportException('Wait until processing has completed.');
        }
        $approvalErrors = [];
        foreach ($drafts as $draft) {
            foreach ($this->validator->validate($draft, groups: ['Default', 'approved']) as $violation) {
                $approvalErrors[] = ['id' => $draft->getId(), 'field' => $violation->getPropertyPath(), 'message' => $violation->getMessage()];
            }
        }
        if ([] === $approvalErrors) {
            // Validate every remaining row before changing any flags. Flush commits
            // the same-row promotions together in one short database transaction.
            foreach ($drafts as $draft) {
                $draft->isDraft = false;
            }
            $this->entityManager->flush();
        }

        return $approvalErrors;
    }

    public function delete(Statement $statement): ?string
    {
        if (\in_array($statement->processingStatus, [ProcessingStatus::Queued, ProcessingStatus::Running], true)) {
            throw new ImportException('Deletion refused: wait for this import to finish.');
        }
        $filename = $statement->storedFilename;
        try {
            $this->entityManager->remove($statement);
            $this->entityManager->flush();
        } catch (\Throwable) {
            throw new ImportException('Statement deletion could not be committed. The original file was retained. Check database availability before retrying.');
        }
        try {
            $this->storage->delete($filename);
        } catch (\Throwable) {
            return 'Statement records were deleted, but its original file could not be removed. Orphaned bytes may remain in private storage.';
        }

        return null;
    }

    public function dispatch(Statement $statement, User $owner): void
    {
        $id = $statement->getId() ?? throw new \LogicException('Statement missing.');
        $ownerId = $owner->getId() ?? throw new \LogicException('Owner missing.');
        try {
            $this->bus->dispatch(new ProcessStatementMessage($id, $ownerId, $statement->storedFilename));
        } catch (\Throwable) {
            // A worker may already have claimed or completed this import.
            $this->statements->transition($id, $statement->storedFilename, ProcessingStatus::Queued, ProcessingStatus::Failed, 'The processing queue is unavailable. Retry when the broker is running.');
            $this->entityManager->refresh($statement);
        }
    }

    /** The same bytes would count every transaction twice, whichever source is chosen. */
    private function refuseDuplicate(string $sha256): void
    {
        $earlier = $this->statements->findNotFailed($sha256);
        if (null !== $earlier) {
            throw new ImportException(\sprintf('This file was already uploaded as "%s" to "%s" on %s. To import it again, delete that statement first.', $earlier->originalFilename, $earlier->source->name, $earlier->uploadedAt->format('Y-m-d')));
        }
    }
}
