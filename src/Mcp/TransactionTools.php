<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\User;
use App\Enum\Direction;
use App\Enum\ProcessingStatus;
use App\Enum\RecurrenceKind;
use App\Enum\TransactionMeaning;
use App\Finance\Entity\Category;
use App\Finance\Entity\Transaction;
use App\Finance\Sql\ReadOnlyQuery;
use App\Repository\CategoryRepository;
use App\Repository\SourceRepository;
use App\Repository\TransactionRepository;
use App\Security\FinanceRecordVoter;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class TransactionTools
{
    private const int LIMIT = 50;
    private const string DATE = 'Y-m-d';

    public function __construct(private EntityManagerInterface $entityManager, private TransactionRepository $transactions, private SourceRepository $sources, private CategoryRepository $categories, private Security $security, private ValidatorInterface $validator, private ReadOnlyQuery $query)
    {
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'search_transactions', description: 'Search approved transactions by description fragment or ids. Set drafts=true and statementId to list drafts. Use afterId for the next 50.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function search(?string $description = null, ?int $statementId = null, ?int $sourceId = null, ?int $categoryId = null, bool $drafts = false, int $afterId = 0): array
    {
        $query = $this->transactions->query()->where('record.isDraft = :draft')->setParameter('draft', $drafts)->andWhere('record.id > :after')->setParameter('after', $afterId);
        if ($drafts) {
            $query->join('record.statement', 's')->andWhere('s.processingStatus = :completed')->setParameter('completed', ProcessingStatus::Completed);
        }
        if (null !== $description) {
            $query->andWhere('record.description LIKE :text')->setParameter('text', '%'.$description.'%');
        }
        foreach (['statement' => $statementId, 'source' => $sourceId, 'category' => $categoryId] as $field => $id) {
            if (null !== $id) {
                $query->andWhere('record.'.$field.' = :'.$field)->setParameter($field, $id);
            }
        }
        $rows = $query->orderBy('record.id')->setMaxResults(self::LIMIT + 1)->getQuery()->getResult();

        return ['transactions' => array_map($this->summary(...), \array_slice($rows, 0, self::LIMIT)), 'truncated' => \count($rows) > self::LIMIT];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'edit_transaction', description: 'Edit supplied draft or approved fields. Use YYYY-MM-DD date, decimal string amount, uppercase currency. To clear a category use set_transaction_category.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    public function edit(int $transactionId, ?string $date = null, ?string $amount = null, ?string $currency = null, ?Direction $direction = null, ?string $description = null, ?int $sourceId = null, ?int $categoryId = null, ?TransactionMeaning $meaning = null, ?RecurrenceKind $recurrence = null): array
    {
        $row = $this->transaction($transactionId);
        $source = null === $sourceId ? $row->source : ($this->sources->find($sourceId) ?? throw new ToolCallException('sourceId: select an existing source.'));
        $category = null === $categoryId ? $row->category : $this->category($categoryId);
        if (null !== $date) {
            $parsed = \DateTimeImmutable::createFromFormat('!'.self::DATE, $date);
            if (false === $parsed || $parsed->format(self::DATE) !== $date) {
                throw new ToolCallException('date: use a valid YYYY-MM-DD date.');
            }
            $row->transactionDate = $parsed;
        }
        $row->source = $source;
        $row->category = $category;
        $row->description = $description ?? $row->description;
        $row->amount = $amount ?? $row->amount;
        $row->currency = $currency ?? $row->currency;
        $row->direction = $direction ?? $row->direction;
        $row->meaning = $meaning ?? $row->meaning;
        $row->recurrence = $recurrence ?? $row->recurrence;
        foreach ($this->validator->validate($row, groups: ['Default', 'approved']) as $error) {
            // Do not leave rejected edits for another tool in this batch to flush.
            $this->entityManager->refresh($row);
            throw new ToolCallException($error->getPropertyPath().': '.$error->getMessage());
        }
        $this->entityManager->flush();

        return $this->summary($row);
    }

    /**
     * @param list<int> $transactionIds
     *
     * @return array<string,int>
     */
    #[McpTool(name: 'set_transaction_category', description: 'Set only category on 1–50 transactions atomically. Explicitly pass null to clear. Returns count actually changed.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    public function categorize(#[Schema(items: ['type' => 'integer'], minItems: 1, maxItems: self::LIMIT, uniqueItems: true)] array $transactionIds, ?int $categoryId): array
    {
        $category = null === $categoryId ? null : $this->category($categoryId);
        $rows = array_map($this->transaction(...), $transactionIds);
        $changed = 0;
        foreach ($rows as $row) {
            if ($row->category !== $category) {
                $row->category = $category;
                ++$changed;
            }
        }
        $this->entityManager->flush();

        return ['changed' => $changed];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'delete_transaction', description: 'Permanently delete a transaction or draft.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    public function delete(int $transactionId): array
    {
        $this->entityManager->remove($this->transaction($transactionId));
        $this->entityManager->flush();

        return ['deleted' => $transactionId];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'read_sql', description: "Read-only SQLite: use financial_transaction.is_draft = 0 unless drafts requested. Always filter spending/expenses by meaning = '".TransactionMeaning::Expense->value."', income by meaning = '".TransactionMeaning::Income->value."'. Report '".TransactionMeaning::Refund->value."' separately, never as an expense; ".TransactionMeaning::OwnAccountTransfer->value.' and '.TransactionMeaning::CreditCardPayment->value.' are neither. Group amount by currency; never total truncated results.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function sql(string $sql): array
    {
        $owner = $this->security->getUser();
        if (!$owner instanceof User) {
            throw new ToolCallException('Authenticate as the finance owner.');
        }
        try {
            return $this->query->execute($owner, $sql);
        } catch (\Exception $e) {
            throw new ToolCallException('sql: '.$e->getMessage());
        }
    }

    private function transaction(int $id): Transaction
    {
        $row = $this->transactions->find($id);
        if (null === $row || !$this->security->isGranted(FinanceRecordVoter::ACCESS, $row)) {
            throw new ToolCallException(\sprintf('transactionId %d: choose an existing transaction or a draft from a completed import.', $id));
        }

        return $row;
    }

    private function category(int $id): Category
    {
        return $this->categories->find($id) ?? throw new ToolCallException('categoryId: select an existing category.');
    }

    /** @return array<string,mixed> */
    private function summary(Transaction $row): array
    {
        return ['id' => $row->getId(), 'statementId' => $row->statement->getId(), 'sourceId' => $row->source->getId(), 'date' => $row->transactionDate?->format(self::DATE), 'description' => $row->description, 'amount' => $row->amount, 'currency' => $row->currency, 'direction' => $row->direction?->value, 'categoryId' => $row->category?->getId(), 'meaning' => $row->meaning->value, 'recurrence' => $row->recurrence->value, 'draft' => $row->isDraft];
    }
}
