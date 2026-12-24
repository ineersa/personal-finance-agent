<?php

declare(strict_types=1);

namespace App\Repository;

use App\Finance\Entity\Rule;
use Doctrine\ORM\EntityManagerInterface;

final readonly class RuleRepository
{
    /** Longer rules together would make every import slow. */
    public const int MAX_TOTAL_LENGTH = 12000;

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function find(int $id): ?Rule
    {
        return $this->entityManager->find(Rule::class, $id);
    }

    public function areTooLong(): bool
    {
        return (int) $this->entityManager->createQuery('SELECT SUM(LENGTH(rule.text)) FROM '.Rule::class.' rule')->getSingleScalarResult() > self::MAX_TOTAL_LENGTH;
    }
}
