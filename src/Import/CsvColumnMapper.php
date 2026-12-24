<?php

declare(strict_types=1);

namespace App\Import;

use App\Enum\InstrumentKind;
use Symfony\AI\Platform\Bridge\Decision\Question\ChoiceQuestion;
use Symfony\AI\Platform\Bridge\Decision\Question\NoulQuestion;

final readonly class CsvColumnMapper
{
    public function __construct(private JevDecisions $jev)
    {
    }

    /**
     * @param non-empty-list<list<string>> $rows
     *
     * @return array{date: int, description: int, debit: int, credit: int, currency: ?int, hasHeader: bool, numberLocale: string}
     */
    public function map(#[\SensitiveParameter] array $rows, string $currency, InstrumentKind $instrument): array
    {
        $samples = $this->sampleRows($rows);
        $columns = [];
        foreach (array_keys($rows[0]) as $column) {
            $columns['column_'.$column] = 'The values under column_'.$column.' across complete sample rows.';
        }
        // Prove what every row can prove. The first row may be a header, so it does not count when others follow.
        $data = \count($rows) > 1 ? \array_slice($rows, 1, preserve_keys: true) : $rows;
        $holds = static fn (\Closure $test): bool => array_all($data, $test);
        $dateTests = $textTests = $pairTests = $pairs = $sides = [];
        foreach (array_keys($rows[0]) as $column) {
            $dateTests['column_'.$column] = static fn (array $row): bool => CsvParser::isDate($row[$column]);
        }
        $dates = array_filter($dateTests, $holds);
        $others = array_filter(array_keys($rows[0]), static fn (int $column): bool => !isset($dates['column_'.$column]));
        // Spreadsheets can have hundreds of unused columns. Two unused columns are never a pair.
        $unused = array_filter($others, static fn (int $column): bool => '' === implode('', array_column($rows, $column)));
        foreach ($others as $debit) {
            if (!$holds(static fn (array $row): bool => self::isAmountOrEmpty($row[$debit]))) {
                $textTests['column_'.$debit] = static fn (array $row): bool => '' !== $row[$debit];
            }
            foreach (array_diff($others, [$debit], \in_array($debit, $unused, true) ? $unused : []) as $credit) {
                $pairs['column_'.$debit.'_out_column_'.$credit.'_in'] = ['debit' => $debit, 'credit' => $credit];
                $pairTests['column_'.$debit.'_out_column_'.$credit.'_in'] = static fn (array $row): bool => self::isAmountOrEmpty($row[$debit]) && self::isAmountOrEmpty($row[$credit]) && ('' === $row[$debit]) !== ('' === $row[$credit]);
            }
        }
        $pairs = array_intersect_key($pairs, array_filter($pairTests, $holds));
        $texts = array_filter($textTests, $holds);
        foreach ([['a valid date', $dates, $dateTests], ['exactly one amount in separate debit and credit columns', $pairs, $pairTests], ['a description', $texts, $textTests]] as [$needed, $found, $tests]) {
            if ([] === $found) {
                throw $this->missing($needed, $data, $tests);
            }
        }
        foreach ($pairs as ['debit' => $column]) {
            $filled = array_values(array_filter($data, static fn (array $row): bool => '' !== $row[$column]));
            // Fewer rows leave the direction unclear in long exports.
            $sides['rows_with_column_'.$column] = [] === $filled ? [] : $this->sampleRows($filled, 24);
        }
        $questions = [
            'date' => new ChoiceQuestion('Which column contains the date on which this statement records a transaction, not a statement period boundary?', array_intersect_key($columns, $dates)),
            'description' => new ChoiceQuestion('Which column contains the merchant, payee or transaction narrative, not an account/card identifier?', array_intersect_key($columns, $texts) + ['none' => 'No column contains it.']),
            // One question for both amounts, because separate questions can choose the same column. A reversed pair would reverse every amount.
            'amounts' => new ChoiceQuestion(['question' => InstrumentKind::CreditCard === $instrument
                ? 'Which column is money out: purchases, fees and interest that increase the credit-card debt? The other one is money in: payments and refunds that reduce it.'
                : 'Which column is money out: purchases, bills, fees, withdrawals and outgoing transfers? The other one is money in: payroll, deposits, refunds and incoming transfers.', 'first_row' => $samples[0]] + $sides,
                array_map(static fn (array $pair): string => 'Money out is in column_'.$pair['debit'].' and money in is in column_'.$pair['credit'].'.', $pairs)
                + ['neither' => 'The columns are not separate columns for money out and money in, for example one amount column for both and an unused column, or the rows do not show it.']),
        ];
        $questions['header'] = new NoulQuestion(['question' => 'Is this first row a header describing columns rather than an actual transaction?', 'first_row' => $samples[0]], 'The first row contains field labels.', 'The first row is a transaction with date and values.');
        $questions['currency_present'] = new NoulQuestion('Is there a dedicated CSV currency column containing currency codes or names?', 'A separate column explicitly specifies each transaction currency.', 'Currency is absent from CSV columns; account context or mention in a transaction description does not count.');
        $questions['currency'] = new ChoiceQuestion('Which column explicitly specifies transaction currency?', $columns);
        $questions['number_format'] = new ChoiceQuestion('Which number format matches the monetary amounts in the CSV sample rows?', [
            'en_US' => 'Decimal point, comma grouping: 1,234.56 or 1234.56; 12.34.',
            'de_DE' => 'Decimal comma, point grouping: 1.234,56 or 1234,56; 12,34.',
            'fr_FR' => 'Decimal comma, space grouping (including non-breaking spaces): 1 234,56 or 1234,56; 12,34.',
        ]);
        $questions['number_format_resolved'] = new NoulQuestion('Do the monetary amounts establish a supported number convention without ambiguity about their magnitude?', 'The amounts establish decimal/grouping usage: 1,234.56, 1.234,56, or 1 234,56 (including non-breaking spaces); unseparated integers also work. Amounts with a decimal separator and two decimals, such as 45.10, are unambiguous. Absent grouping does not need to be inferred.', 'Separators leave the monetary magnitude ambiguous (for example only 1,234), or the amounts mix incompatible or unsupported conventions.');
        $answers = $this->jev->evaluate(['source_currency' => $currency, 'instrument' => $instrument->value, 'rows' => $samples], $questions);
        if (!$answers->getNoul('number_format_resolved')->isTrue(0.7)) {
            throw new ImportException('The number format is unresolved. Export amounts with unambiguous decimal and grouping separators.');
        }
        if ($answers->getNoul('header')->getProbability() <= 0.3 && array_all($pairs, static fn (array $pair): bool => \in_array('', [implode('', array_column($rows, $pair['debit'])), implode('', array_column($rows, $pair['credit']))], true))) {
            throw new ImportException('Only one of the two amount columns has values and there is no header, so money in cannot be told from money out. Use a period that contains both, or an export with a header.');
        }
        $amountAnswer = $answers->getChoice('amounts');
        $mapping = $pairs[$amountAnswer->getChoice()] ?? null;
        $date = array_search($answers->getChoice('date')->getChoice(), array_keys($columns), true);
        $description = array_search($answers->getChoice('description')->getChoice(), array_keys($columns), true);
        if (false === $description) {
            throw $this->missing('a description', $data, $textTests);
        }
        if (false === $date || null === $mapping || $amountAnswer->getProbabilities()[$amountAnswer->getChoice()] < 0.7) {
            throw new ImportException('It is unclear which amount column is money out and which is money in.');
        }
        $mapping += ['date' => $date, 'description' => $description];
        $currencyColumn = null;
        $currencySupport = $answers->getNoul('currency_present')->getProbability();
        if ($currencySupport > 0.3 && $currencySupport < 0.7) {
            throw new ImportException('It is unclear whether the file specifies a separate currency.');
        }
        if ($currencySupport >= 0.7) {
            $currencyColumn = array_search($answers->getChoice('currency')->getChoice(), array_keys($columns), true);
            if (false === $currencyColumn || \in_array($currencyColumn, $mapping, true)) {
                throw new ImportException('The currency mapping is contradictory.');
            }
        }
        $header = $answers->getNoul('header')->getProbability();
        if ($header > 0.3 && $header < 0.7) {
            throw new ImportException('It is unclear whether the file contains a header.');
        }

        return ['date' => $mapping['date'], 'description' => $mapping['description'], 'debit' => $mapping['debit'], 'credit' => $mapping['credit'], 'currency' => $currencyColumn, 'hasHeader' => $header >= 0.7, 'numberLocale' => $answers->getChoice('number_format')->getChoice()];
    }

    private static function isAmountOrEmpty(#[\SensitiveParameter] string $cell): bool
    {
        return 1 === preg_match('/\A[\d.,\s\x{A0}\x{202F}]*\z/u', $cell);
    }

    /**
     * Names the first record that breaks the best candidate, when most records satisfy it.
     *
     * @param non-empty-array<int, list<string>>          $rows
     * @param array<string, \Closure(list<string>): bool> $tests
     */
    private function missing(string $needed, #[\SensitiveParameter] array $rows, array $tests): ImportException
    {
        $fewest = \count($rows) / 2;
        $record = null;
        foreach ($tests as $test) {
            $failed = array_filter($rows, static fn (array $row): bool => !$test($row));
            if ([] !== $failed && \count($failed) < $fewest) {
                $fewest = \count($failed);
                $record = array_key_first($failed) + 1;
            }
        }

        return new ImportException('Every record needs '.$needed.'. '.(null === $record ? 'No column provides it.' : 'Record '.$record.' does not have it.'));
    }

    /**
     * @param non-empty-list<list<string>> $rows
     *
     * @return list<array<string, string>>
     */
    private function sampleRows(#[\SensitiveParameter] array $rows, int $max = 8): array
    {
        $samples = [];
        // Preserve rare credit/debit occupancy patterns before filling evenly spaced samples.
        $indices = [0];
        $patterns = [];
        foreach ($rows as $index => $row) {
            $pattern = implode('', array_map(static fn (string $cell): string => '' === $cell ? '0' : '1', $row));
            if (!isset($patterns[$pattern])) {
                $patterns[$pattern] = true;
                $indices[] = $index;
            }
        }
        $indices = \array_slice(array_values(array_unique([...$indices, ...array_map(static fn (int $i): int => (int) floor($i * (\count($rows) - 1) / ($max - 1)), range(0, $max - 1))])), 0, $max);
        foreach ($indices as $index) {
            $sample = [];
            foreach ($rows[$index] as $column => $value) {
                $sample['column_'.$column] = mb_substr($value, 0, 512);
            }
            $samples[] = $sample;
        }

        return $samples;
    }
}
