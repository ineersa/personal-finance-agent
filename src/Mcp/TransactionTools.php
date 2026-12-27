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
    public const string SQL = 'read_sql';
    /** The client always sees this, a skill only after it has been read. Each table is one line: name(columns): notes. */
    private const string SQL_DESCRIPTION = "Run one read-only SQLite SELECT. PRAGMA is not allowed; the tables are:\n"
        ."financial_transaction(id, transaction_date, amount, currency, direction, description, is_draft, meaning, recurrence, statement_id, source_id, category_id): transaction_date is YYYY-MM-DD, amount is decimal text, category_id can be NULL.\n"
        .'- meaning: '.TransactionMeaning::Expense->value.', '.TransactionMeaning::Income->value.', '.TransactionMeaning::Refund->value.', '.TransactionMeaning::OwnAccountTransfer->value.', '.TransactionMeaning::CreditCardPayment->value.', '.TransactionMeaning::Unknown->value.". Filter by it: refunds are not expenses, and transfers and card payments are neither spending nor income. direction (Credit, Debit) and the sign of amount do not tell; use ABS.\n"
        .'- recurrence, independent of meaning: '.RecurrenceKind::RecurringBill->value.', '.RecurrenceKind::Subscription->value.', '.RecurrenceKind::OtherRecurring->value.', '.RecurrenceKind::NonRecurring->value.', '.RecurrenceKind::Unknown->value.".\n"
        ."- is_draft = 0 unless drafts are requested.\n"
        ."category(id, name, description): names can repeat.\n"
        ."source(id, name, description, currency, instrument_kind): an account or card, not a merchant.\n"
        ."rule(id, text, source_id): lasting facts the owner saved about their money. source_id is NULL when a rule is for all sources.\n"
        ."statement(id, original_filename, statement_date, processing_status, source_id, sha256): sha256 is the checksum of the imported file.\n"
        ."currency_rate(day, currency, rate, is_provisional): units per 1 EUR, decimal text. Every day has a row, weekends included. EUR has none.\n"
        .'Group amounts by currency. Never total a truncated result.';
    private const int LIMIT = 50;
    private const string DATE = 'Y-m-d';
    // Parameter-level schemas would still advertise the PHP default (null) to clients.
    private const array CLASSIFICATION = [
        'meaning' => ['type' => 'string', 'enum' => [TransactionMeaning::Expense->value, TransactionMeaning::Income->value, TransactionMeaning::Refund->value, TransactionMeaning::OwnAccountTransfer->value, TransactionMeaning::CreditCardPayment->value, TransactionMeaning::Unknown->value]],
        'recurrence' => ['type' => 'string', 'enum' => [RecurrenceKind::RecurringBill->value, RecurrenceKind::Subscription->value, RecurrenceKind::OtherRecurring->value, RecurrenceKind::NonRecurring->value, RecurrenceKind::Unknown->value]],
    ];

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
    #[McpTool(name: 'edit_transaction', description: 'Edit one draft or approved transaction. For meaning and recurrence pass enum strings, never null; omit unchanged fields. Use YYYY-MM-DD date, decimal string amount, uppercase currency. To clear a category use set_transaction_category.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    #[Schema(definition: [
        'type' => 'object',
        'required' => ['transactionId'],
        'properties' => [
            'transactionId' => ['type' => 'integer'],
            'date' => ['type' => ['string', 'null']],
            'amount' => ['type' => ['string', 'null']],
            'currency' => ['type' => ['string', 'null']],
            'direction' => ['type' => ['string', 'null'], 'enum' => [Direction::Credit->value, Direction::Debit->value, null]],
            'description' => ['type' => ['string', 'null']],
            'sourceId' => ['type' => ['integer', 'null']],
            'categoryId' => ['type' => ['integer', 'null']],
            ...self::CLASSIFICATION,
        ],
    ])]
    public function edit(int $transactionId, ?string $date = null, ?string $amount = null, ?string $currency = null, ?Direction $direction = null, ?string $description = null, ?int $sourceId = null, ?int $categoryId = null, ?TransactionMeaning $meaning = null, ?RecurrenceKind $recurrence = null): array
    {
        if (null === ($date ?? $amount ?? $currency ?? $direction ?? $description ?? $sourceId ?? $categoryId ?? $meaning ?? $recurrence)) {
            throw new ToolCallException('Supply at least one field to edit.');
        }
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

        if (null !== $meaning || null !== $recurrence) {
            $this->entityManager->refresh($row);
            if ((null !== $meaning && $row->meaning !== $meaning) || (null !== $recurrence && $row->recurrence !== $recurrence)) {
                throw new ToolCallException('Stored classification differs from the requested edit. Check the transaction before making further changes.');
            }
        }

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

    /**
     * @param list<int> $transactionIds
     *
     * @return array<string,int>
     */
    #[McpTool(name: 'set_transaction_classification', description: 'Set meaning, recurrence or both atomically on 1–50 distinct completed drafts or approved transactions. Pass enum strings, never null. Omit unchanged fields. Returns count actually changed.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    #[Schema(definition: [
        'type' => 'object',
        'required' => ['transactionIds'],
        'properties' => [
            'transactionIds' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1, 'maxItems' => self::LIMIT, 'uniqueItems' => true],
            ...self::CLASSIFICATION,
        ],
    ])]
    public function classify(array $transactionIds, ?TransactionMeaning $meaning = null, ?RecurrenceKind $recurrence = null): array
    {
        if (null === $meaning && null === $recurrence) {
            throw new ToolCallException('Supply meaning, recurrence or both.');
        }
        $rows = array_map($this->transaction(...), $transactionIds);
        $changed = 0;
        foreach ($rows as $row) {
            $newMeaning = $meaning ?? $row->meaning;
            $newRecurrence = $recurrence ?? $row->recurrence;
            if ($row->meaning !== $newMeaning || $row->recurrence !== $newRecurrence) {
                $row->meaning = $newMeaning;
                $row->recurrence = $newRecurrence;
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
    #[McpTool(name: self::SQL, description: self::SQL_DESCRIPTION, annotations: new ToolAnnotations(readOnlyHint: true))]
    public function sql(string $sql): array
    {
        $owner = $this->security->getUser();
        if (!$owner instanceof User) {
            throw new ToolCallException('Authenticate as the finance owner.');
        }
        try {
            return $this->query->execute($owner, $sql);
        } catch (\Exception $e) {
            throw self::sqlError($e);
        }
    }

    public static function sqlError(\Exception $error): ToolCallException
    {
        $structure = 1 === preg_match('/no such (column|table)|not authorized/', $error->getMessage());

        return new ToolCallException('sql: '.$error->getMessage().($structure ? '. The tables and their columns are in the description of '.self::SQL.'.' : ''));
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
