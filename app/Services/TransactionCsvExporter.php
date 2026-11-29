<?php

namespace App\Services;

use App\Models\Transaction;
use Generator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Turns transactions into the rows of a CSV export, and says how many rows
 * an export writes.
 *
 * The header stays in English whatever the user's language: the file is meant
 * to be read by spreadsheets and other apps, and a stable header is what makes
 * it importable again.
 *
 * One row per transaction, a part of a split being a transaction of its own.
 * Under a cashflow block filter only the transactions
 * {@see CashflowBlockQuery::blockFilter()} keeps, the way the analysis drawer
 * reads that list. The rows and their count both go through it.
 */
class TransactionCsvExporter
{
    /** Relations a row reads, eager loaded by {@see self::withRowRelations()}. */
    private const RELATIONS = ['account.bank', 'category', 'labels'];

    /** @var list<string> */
    public const HEADER = [
        'Date',
        'Description',
        'Amount',
        'Currency',
        'Account',
        'Bank',
        'Category',
        'Labels',
        'Notes',
        'Creditor',
        'Debtor',
    ];

    public function __construct(private readonly CashflowBlockQuery $blocks) {}

    /**
     * Eager loads what the rows read.
     *
     * @param  Builder<Transaction>  $transactions
     * @return Builder<Transaction>
     */
    public function withRowRelations(Builder $transactions): Builder
    {
        return $transactions->with(self::RELATIONS);
    }

    /**
     * How many rows the export of these transactions writes.
     *
     * A cashflow block filter is read row by row in PHP, so under it the
     * transactions are read as the export does, and the filter's date range
     * does not limit how many that reads. Every other filter is counted in SQL.
     *
     * @param  Builder<Transaction>  $transactions  filtered, not sorted
     * @param  array<string, mixed>  $filters
     */
    public function countRows(Builder $transactions, array $filters): int
    {
        if (! empty($filters['cashflow_block'])) {
            return $this->countKept($transactions, $filters)['rows'];
        }

        return $transactions->count();
    }

    /**
     * Both counts an export reports before streaming: its rows, and those
     * whose description is still encrypted on the device and so is written
     * empty. Under a cashflow block filter the transactions are read once for
     * both; otherwise two counts run in SQL.
     *
     * @param  Builder<Transaction>  $transactions  filtered, not sorted
     * @param  array<string, mixed>  $filters
     * @return array{rows: int, encrypted: int}
     */
    public function countRowsAndEncryptedDescriptions(Builder $transactions, array $filters): array
    {
        if (! empty($filters['cashflow_block'])) {
            return $this->countKept($transactions, $filters);
        }

        return [
            'rows' => (clone $transactions)->count(),
            'encrypted' => (clone $transactions)->whereNotNull('description_iv')->count(),
        ];
    }

    /**
     * Reads the transactions once, counting the ones the export writes and
     * those of them with an encrypted description.
     *
     * @param  Builder<Transaction>  $transactions
     * @param  array<string, mixed>  $filters
     * @return array{rows: int, encrypted: int}
     */
    private function countKept(Builder $transactions, array $filters): array
    {
        $counts = ['rows' => 0, 'encrypted' => 0];

        foreach ($this->kept($this->withRowRelations(clone $transactions)->lazy(500), $filters) as $transaction) {
            $counts['rows']++;

            if ($transaction->description_iv !== null) {
                $counts['encrypted']++;
            }
        }

        return $counts;
    }

    /**
     * The rows these transactions write, in their order, each loaded through
     * {@see self::withRowRelations()}.
     *
     * @param  iterable<Transaction>  $transactions
     * @param  array<string, mixed>  $filters
     * @return Generator<int, list<string>>
     */
    public function rows(iterable $transactions, array $filters): Generator
    {
        foreach ($this->kept($transactions, $filters) as $transaction) {
            yield $this->row($transaction);
        }
    }

    /**
     * The transactions an export writes: all of them, or under a cashflow
     * block filter only the ones in the block.
     *
     * @param  iterable<Transaction>  $transactions
     * @param  array<string, mixed>  $filters
     * @return Generator<int, Transaction>
     */
    private function kept(iterable $transactions, array $filters): Generator
    {
        $inBlock = $this->blocks->blockFilter($filters);

        foreach ($transactions as $transaction) {
            if ($inBlock === null || $inBlock($transaction)) {
                yield $transaction;
            }
        }
    }

    /**
     * One transaction's row. Fields still encrypted on the device (legacy
     * client-side encryption) are written empty: the server cannot read them,
     * and ciphertext in a spreadsheet is noise.
     *
     * @return list<string>
     */
    private function row(Transaction $transaction): array
    {
        $account = $transaction->account;

        return [
            $transaction->transaction_date->format('Y-m-d'),
            $this->text($transaction->description_iv === null ? $transaction->description : null),
            // A plain decimal with no symbol and no grouping, so every
            // spreadsheet locale reads it as a number. Every amount here is
            // stored in cents, whatever the currency, so two decimals it is.
            number_format($transaction->amount / 100, 2, '.', ''),
            $transaction->currency_code,
            $this->text($account?->name_iv === null ? $account?->name : null),
            $this->text($account?->bank?->name),
            $this->text($transaction->category?->name),
            $this->text($transaction->labels->pluck('name')->join(', ')),
            $this->text($transaction->notes_iv === null ? $transaction->notes : null),
            $this->text($transaction->creditor_name),
            $this->text($transaction->debtor_name),
        ];
    }

    /**
     * A spreadsheet runs a cell that starts with one of these as a formula, and
     * descriptions come straight from the bank. A leading quote keeps it text.
     */
    private function text(?string $value): string
    {
        $value ??= '';

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
