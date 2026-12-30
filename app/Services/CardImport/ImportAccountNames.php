<?php

namespace App\Services\CardImport;

use App\Models\ImportAccount;
use App\Models\User;
use App\Services\Ynab\YnabClientFactory;
use App\Services\Ynab\YnabException;

/** Fills in the YNAB names of import accounts that don't have one yet (carried over from the old settings). */
class ImportAccountNames
{
    public function __construct(private readonly YnabClientFactory $ynab) {}

    /** Calls YNAB only when a name is missing. If YNAB fails, the bank label is shown and the next visit tries again. */
    public function fillMissing(User $user): void
    {
        $unnamed = $user->importAccounts()->where('name', '')->get();
        if ($unnamed->isEmpty() || ! $user->hasYnabToken()) {
            return;
        }

        try {
            $names = array_column($this->ynab->forUser($user)->accounts($user->ynabPlanId()), 'name', 'id');
        } catch (YnabException) {
            return;
        }

        $unnamed->each(function (ImportAccount $account) use ($names): void {
            if (isset($names[$account->ynab_id])) {
                $account->update(['name' => trim((string) preg_replace('/\s+/u', ' ', $names[$account->ynab_id]))]);
            }
        });
    }
}
