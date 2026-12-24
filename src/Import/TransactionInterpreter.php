<?php

declare(strict_types=1);

namespace App\Import;

use App\Enum\InstrumentKind;
use App\Enum\RecurrenceKind;
use App\Enum\TransactionMeaning;
use Symfony\AI\Platform\Bridge\Decision\Question\ChoiceQuestion;
use Symfony\AI\Platform\Bridge\Decision\Question\NoulQuestion;

final readonly class TransactionInterpreter
{
    /** The decision server accepts at most 512 questions per request, and each row has 6. */
    private const int ROWS_PER_REQUEST = 80;

    public function __construct(private JevDecisions $jev, private LocalClassification $local, private OwnerFacts $ownerFacts)
    {
    }

    /**
     * @param list<ParsedTransactionDTO> $transactions Only rows from one authorized source
     * @param array<string, string>      $categories   Shared category names and descriptions
     * @param list<string>               $sourceFacts  What the owner says about this source
     *
     * @return list<ParsedTransactionDTO>
     */
    public function interpret(#[\SensitiveParameter] array $transactions, InstrumentKind $instrument, array $categories, #[\SensitiveParameter] array $sourceFacts): array
    {
        if ([] === $categories) {
            throw new ImportException('Configure the shared category catalog before processing statements.');
        }
        $meanings = [
            'expense' => 'A purchase, bill, fee or loan payment. A payment to a credit card is not an expense.',
            'income' => 'Earned or received income such as wages or interest; excludes refunds, own-account transfers and card balance payments.',
            'refund' => 'A reversal or return of a previous purchase or charge; not salary or an account transfer.',
            'own_account_transfer' => 'Money explicitly moved between accounts belonging to the same owner, including savings and investments; not an unrelated incoming payment or credit-card payment.',
            'credit_card_payment' => 'A payment toward a credit-card balance: money sent from a bank account to a credit card, or a payment received on a credit-card statement. Excludes purchases made with a card, salary and merchant refunds.',
        ];
        $recurrences = [
            'recurring_bill' => 'A periodic service, rent, utility, fee or loan bill; amounts may vary. Excludes subscription/membership products.',
            'subscription' => 'A recurring subscription or membership, monthly or annual, such as streaming, software or gym membership.',
            'other_recurring' => 'Clearly periodic activity other than a bill or subscription, such as payroll or a scheduled contribution.',
            'non_recurring' => 'An ordinary purchase or isolated transaction with no recurring contract or scheduled payment evidence. Repeated grocery/cafe visits alone are not recurring bills.',
        ];
        $evidence = [
            'category' => [
                'Does the description of this transaction identify what was bought, paid, received or moved?',
                'It names a merchant, service, bill, payer or purpose, a transfer explicitly between the owner’s own accounts, or a credit-card payment. A payment received on a credit-card statement is a credit-card payment.',
                'It is only a reference number, or a payment, transfer, withdrawal or deposit that does not say who or what it is for.',
            ],
            'meaning' => [
                'Does the description of this transaction identify what kind of money movement it is?',
                'It names a merchant, service, bill, interest, payer or refund, a transfer explicitly between the owner’s own accounts, or a credit-card payment. A payment received on a credit-card statement is a credit-card payment.',
                'It is only a reference number, or a payment, transfer, withdrawal or deposit that does not say who or what it is for.',
            ],
            'recurrence' => [
                'Does the description of this transaction identify what kind of purchase, bill, income or other activity it is?',
                'It names a merchant, service, bill, payer or purpose, enough to recognize an ordinary purchase, a regular bill, a membership, periodic income or a scheduled transfer between the owner’s own accounts.',
                'It is only a reference number, or a generic payment, transfer, withdrawal or deposit with no merchant or purpose.',
            ],
        ];
        $statementType = InstrumentKind::CreditCard === $instrument ? 'Credit-card statement: charges increase debt; received account payments reduce this credit-card debt.' : 'Bank-account statement: debit is money leaving this account; credit is money arriving.';
        $result = [];
        foreach (array_chunk($transactions, self::ROWS_PER_REQUEST) as $chunk) {
            $questions = [];
            foreach ($chunk as $index => $transaction) {
                $id = 'transaction_'.$index;
                $facts = ['date' => $transaction->date->format('Y-m-d'), 'description' => mb_substr($transaction->description, 0, 512), 'amount' => $transaction->amount, 'currency' => $transaction->currency, 'direction' => $transaction->direction->value];
                // Each question carries its own transaction: looking rows up in a shared list mixes up neighbours in long statements.
                $questions[$id.'_category'] = new ChoiceQuestion(['question' => 'Which category describes this transaction?', 'transaction' => $facts], $categories);
                $questions[$id.'_meaning'] = new ChoiceQuestion(['question' => 'Which meaning from `meaning_options` describes this transaction?', 'transaction' => $facts], array_fill_keys(array_keys($meanings), null));
                $questions[$id.'_recurrence'] = new ChoiceQuestion(['question' => 'Which recurrence from `recurrence_options` describes this transaction?', 'transaction' => $facts], array_fill_keys(array_keys($recurrences), null));
                foreach ($evidence as $dimension => [$question, $supported, $unsupported]) {
                    $questions[$id.'_'.$dimension.'_supported'] = new NoulQuestion(['question' => $question, 'transaction' => $facts], $supported, $unsupported);
                }
            }
            $answers = $this->jev->evaluate(['source_context' => ['instrument_kind' => $instrument->value, 'statement_type' => $statementType], 'meaning_options' => $meanings, 'recurrence_options' => $recurrences], $questions);
            foreach ($chunk as $index => $transaction) {
                $id = 'transaction_'.$index;
                $category = $answers->getNoul($id.'_category_supported')->isTrue(0.7) ? $answers->getChoice($id.'_category')->getChoice() : null;
                if (null !== $category && !\array_key_exists($category, $categories)) {
                    throw new ImportException('Jev selected a category outside the shared catalog.');
                }
                $meaning = $answers->getNoul($id.'_meaning_supported')->isTrue(0.7) ? TransactionMeaning::tryFrom($answers->getChoice($id.'_meaning')->getChoice()) : TransactionMeaning::Unknown;
                $recurrence = $answers->getNoul($id.'_recurrence_supported')->isTrue(0.7) ? RecurrenceKind::tryFrom($answers->getChoice($id.'_recurrence')->getChoice()) : RecurrenceKind::Unknown;
                if (null === $meaning || null === $recurrence) {
                    throw new ImportException('Jev selected an unsupported transaction interpretation.');
                }
                $result[] = new ParsedTransactionDTO($transaction->rowNumber, $transaction->date, $transaction->description, $transaction->amount, $transaction->currency, $transaction->direction, $category, $meaning, $recurrence);
            }
        }

        $result = $this->local->fill($result, $statementType, $categories, $meanings, $recurrences);

        // Last, because the owner's word counts more than a guess.
        return $this->ownerFacts->apply($result, $sourceFacts, $instrument, $categories, $meanings, $recurrences);
    }
}
