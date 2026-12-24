<?php

declare(strict_types=1);

namespace App\Repository;

use App\Enum\ProcessingStatus;
use App\Finance\Entity\Source;
use App\Finance\Entity\Statement;
use App\Finance\Entity\Transaction;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final readonly class StatementRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function query(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()->select('record')->from(Statement::class, 'record');
    }

    public function find(int $id): ?Statement
    {
        return $this->entityManager->find(Statement::class, $id);
    }

    public function findActive(Source $source, string $sha256): ?Statement
    {
        return $this->entityManager->getRepository(Statement::class)->findOneBy(['source' => $source, 'sha256' => $sha256, 'processingStatus' => [ProcessingStatus::Queued, ProcessingStatus::Running]]);
    }

    public function findNotFailed(string $sha256): ?Statement
    {
        return $this->entityManager->getRepository(Statement::class)->findOneBy(['sha256' => $sha256, 'processingStatus' => [ProcessingStatus::Queued, ProcessingStatus::Running, ProcessingStatus::Completed]]);
    }

    public function refresh(Statement $statement): void
    {
        $this->entityManager->refresh($statement);
    }

    public function transition(int $id, string $filename, ProcessingStatus $from, ProcessingStatus $to, ?string $error = null, bool $withoutTransactions = false): bool
    {
        $query = $this->entityManager->createQueryBuilder()
            ->update(Statement::class, 'record')
            ->set('record.processingStatus', ':to')
            ->set('record.processingError', ':error')
            ->where('record.id = :id')
            ->andWhere('record.storedFilename = :filename')
            ->andWhere('record.processingStatus = :from')
            ->setParameter('to', $to->value)
            ->setParameter('error', $error)
            ->setParameter('id', $id)
            ->setParameter('filename', $filename)
            ->setParameter('from', $from->value);
        if ($withoutTransactions) {
            $transactions = $this->entityManager->createQueryBuilder()->select('transaction.id')->from(Transaction::class, 'transaction')->where('transaction.statement = :id');
            $query->andWhere($query->expr()->not($query->expr()->exists($transactions->getDQL())));
        }

        return 1 === $query->getQuery()->execute();
    }

    public function hasActiveImports(): bool
    {
        return 0 < (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(record.id)')->from(Statement::class, 'record')
            ->where('record.processingStatus IN (:statuses)')
            ->setParameter('statuses', [ProcessingStatus::Queued->value, ProcessingStatus::Running->value])
            ->getQuery()->getSingleScalarResult();
    }
}
