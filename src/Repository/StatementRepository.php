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

    /**
     * @param list<string> $hashes
     *
     * @return array<string, list<array{id: int, source: string, status: ProcessingStatus, drafts: int, approved: int}>> by SHA-256
     */
    public function summariesByHash(array $hashes): array
    {
        $rows = $this->query()
            ->select('record.sha256, record.id, source.name, record.processingStatus, COUNT(transaction.id) AS total, SUM(CASE WHEN transaction.isDraft = true THEN 1 ELSE 0 END) AS drafts')
            ->join('record.source', 'source')
            ->leftJoin('record.transactions', 'transaction')
            ->where('record.sha256 IN (:hashes)')
            ->setParameter('hashes', $hashes)
            ->groupBy('record.id')
            ->orderBy('record.id', 'ASC')
            ->getQuery()->getArrayResult();
        $summaries = [];
        foreach ($rows as $row) {
            $summaries[$row['sha256']][] = ['id' => $row['id'], 'source' => $row['name'], 'status' => $row['processingStatus'], 'drafts' => (int) $row['drafts'], 'approved' => (int) $row['total'] - (int) $row['drafts']];
        }

        return $summaries;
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
