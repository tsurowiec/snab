<?php

namespace App\Services\CardImport;

use App\Models\CardTransaction;
use App\Models\User;
use App\Services\Ynab\YnabClient;
use App\Services\Ynab\YnabClientFactory;
use App\Services\Ynab\YnabException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Sends the user's not-yet-recorded card transactions to the YNAB account each was imported into.
 * They are created unapproved and uncleared, as new imports to review in YNAB. Each one carries an
 * import_id derived from the dedup hash, so YNAB never creates the same transaction twice either.
 */
class YnabExporter
{
    private const CHUNK = 100;

    public function __construct(private readonly YnabClientFactory $ynab) {}

    /** @param  string|null  $ynabAccountId  only this account; null = all */
    public function pendingCount(User $user, ?string $ynabAccountId = null): int
    {
        return $this->pending($user, $ynabAccountId)->count();
    }

    /**
     * Rows stored before an account could be chosen have none ('') and are never sent.
     *
     * @return HasMany<CardTransaction, User>
     */
    private function pending(User $user, ?string $ynabAccountId): HasMany
    {
        return $user->cardTransactions()
            ->where('status', CardTransaction::STATUS_NEW)
            ->where('ynab_account_id', '!=', '')
            ->when($ynabAccountId !== null, fn ($q) => $q->where('ynab_account_id', $ynabAccountId));
    }

    /**
     * Send the unsent transactions of one account, or of all.
     * An account YNAB refuses doesn't stop the others; the first error is thrown once all were tried.
     *
     * @return array{sent: int, alreadyInYnab: int}
     *
     * @throws YnabException
     */
    public function export(User $user, ?string $ynabAccountId = null): array
    {
        $client = $this->ynab->forUser($user);
        $planId = $user->ynabPlanId();
        $sent = 0;
        $alreadyInYnab = 0;
        $error = null;

        foreach ($this->pending($user, $ynabAccountId)->orderBy('occurred_at')->get()->groupBy('ynab_account_id') as $accountId => $transactions) {
            try {
                $result = $this->send($client, $planId, (string) $accountId, $transactions);
                $sent += $result['sent'];
                $alreadyInYnab += $result['alreadyInYnab'];
            } catch (YnabException $e) {
                $error ??= $e;
            }
        }

        if ($error !== null) {
            throw $error;
        }

        return ['sent' => $sent, 'alreadyInYnab' => $alreadyInYnab];
    }

    /**
     * @param  Collection<int, CardTransaction>  $transactions
     * @return array{sent: int, alreadyInYnab: int}
     *
     * @throws YnabException
     */
    private function send(YnabClient $client, string $planId, string $accountId, Collection $transactions): array
    {
        $sent = 0;
        $alreadyInYnab = 0;

        foreach ($transactions->chunk(self::CHUNK) as $chunk) {
            /** @var array<string, CardTransaction> $byImportId */
            $byImportId = $chunk->keyBy(fn (CardTransaction $t): string => $t->importId())->all();

            $result = $client->createTransactions($planId, array_values(array_map(
                fn (CardTransaction $t): array => self::payload($t, $accountId),
                $byImportId,
            )));

            foreach ($result['transactions'] as $created) {
                $tx = $byImportId[$created['import_id'] ?? ''] ?? null;
                $tx?->update(['status' => CardTransaction::STATUS_RECORDED, 'ynab_transaction_id' => $created['id'] ?? null]);
                $sent += $tx ? 1 : 0;
            }

            foreach ($result['duplicate_import_ids'] as $importId) {
                ($byImportId[$importId] ?? null)?->update(['status' => CardTransaction::STATUS_RECORDED]);
                $alreadyInYnab++;
            }
        }

        return ['sent' => $sent, 'alreadyInYnab' => $alreadyInYnab];
    }

    /** @return array<string, mixed> */
    public static function payload(CardTransaction $t, string $accountId): array
    {
        return [
            'account_id' => $accountId,
            'date' => $t->occurred_at->toDateString(),
            'amount' => $t->amount,
            'payee_name' => Str::limit($t->description, 200, ''),
            'memo' => null,
            'cleared' => 'uncleared',
            'approved' => false,
            'import_id' => $t->importId(),
        ];
    }
}
