<?php

namespace App\Services\CardImport;

use App\Models\CardTransaction;
use App\Models\ImportAccount;

/** Dedups extracted rows against what was already imported into the account, and stores the new ones. */
class CardImportService
{
    /**
     * Combine the rows of several screenshots, which may overlap. A row with a time is one transaction however often
     * it shows up. Without a time, two equal purchases on one day look the same, so such a row is kept as many times
     * as the screenshot with the most copies of it shows it, numbered by occurrence.
     *
     * @param  list<list<ExtractedTransaction>>  $screenshots
     * @return list<ExtractedTransaction> newest first
     */
    public function merge(array $screenshots): array
    {
        $unique = [];

        foreach ($screenshots as $rows) {
            $counts = [];
            foreach ($rows as $row) {
                if (! $row->hasTime) {
                    $key = $row->withOccurrence(1)->hash();
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                    $row = $row->withOccurrence($counts[$key]);
                }
                $unique[$row->hash()] ??= $row;
            }
        }

        $merged = array_values($unique);
        usort($merged, fn (ExtractedTransaction $a, ExtractedTransaction $b): int => $b->occurredAt <=> $a->occurredAt);

        return $merged;
    }

    /**
     * Mark each row a duplicate if its hash is already stored for the account or appears earlier in the batch.
     *
     * @param  list<ExtractedTransaction>  $rows
     * @return list<array{transaction: ExtractedTransaction, duplicate: bool}>
     */
    public function preview(ImportAccount $account, array $rows): array
    {
        $hashes = array_map(fn (ExtractedTransaction $t): string => $t->hash(), $rows);
        $stored = array_flip(CardTransaction::withoutGlobalScopes()
            ->where('user_id', $account->user_id)
            ->where('ynab_account_id', $account->ynab_id)
            ->whereIn('hash', $hashes)
            ->pluck('hash')
            ->all());
        $seen = [];
        $result = [];

        foreach ($rows as $i => $row) {
            $hash = $hashes[$i];
            $result[] = ['transaction' => $row, 'duplicate' => isset($stored[$hash]) || isset($seen[$hash])];
            $seen[$hash] = true;
        }

        return $result;
    }

    /**
     * Store rows that aren't stored yet. Safe against repeats and races thanks to the
     * (user_id, ynab_account_id, hash) unique index.
     *
     * @param  list<ExtractedTransaction>  $rows
     * @return array{saved: int, skipped: int}
     */
    public function store(ImportAccount $account, array $rows): array
    {
        $now = now();
        $records = [];

        foreach ($rows as $row) {
            $records[$row->hash()] ??= [
                'user_id' => $account->user_id,
                'ynab_account_id' => $account->ynab_id,
                'source' => $account->type,
                'occurred_at' => $row->occurredAt->format('Y-m-d H:i:00'),
                'description' => $row->description,
                'amount' => $row->amount,
                'currency' => $row->currency,
                'original_amount' => $row->originalAmount,
                'original_currency' => $row->originalCurrency,
                'hash' => $row->hash(),
                'status' => CardTransaction::STATUS_NEW,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $saved = $records === [] ? 0 : CardTransaction::withoutGlobalScopes()->insertOrIgnore(array_values($records));

        return ['saved' => $saved, 'skipped' => count($rows) - $saved];
    }
}
