<?php

declare(strict_types=1);

namespace App\Repository;

use App\Finance\Entity\Rule;
use App\Finance\Entity\Source;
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

    /** @return list<string> What the owner says about a source: its description and the rules that apply to it */
    public function findFacts(Source $source): array
    {
        $facts = null === $source->description || '' === trim($source->description) ? [] : ['This account: '.$source->description];
        if ($this->areTooLong()) {
            return $facts;
        }

        return [...$facts, ...$this->entityManager->createQuery('SELECT rule.text FROM '.Rule::class.' rule WHERE rule.source IS NULL OR rule.source = :source ORDER BY rule.id')
            ->setParameter('source', $source)
            ->getSingleColumnResult()];
    }

    public function areTooLong(): bool
    {
        return (int) $this->entityManager->createQuery('SELECT SUM(LENGTH(rule.text)) FROM '.Rule::class.' rule')->getSingleScalarResult() > self::MAX_TOTAL_LENGTH;
    }
}
