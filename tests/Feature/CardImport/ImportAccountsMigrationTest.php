<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;

it('carries the old account settings and imported rows over', function () {
    $migration = require database_path('migrations/2026_12_30_000001_create_import_accounts_table.php');
    $migration->down();

    [$both, $same, $none] = User::factory()->count(3)->create();
    $both->setSetting('card_import_ynab_account_id', 'acc-r');
    $both->setSetting('alior_ynab_account_id', 'acc-a');
    $same->setSetting('card_import_ynab_account_id', 'acc-x');
    $same->setSetting('alior_ynab_account_id', 'acc-x');
    foreach ([$both, $none] as $user) {
        DB::table('card_transactions')->insert([
            'user_id' => $user->id, 'occurred_at' => '2026-11-15 10:00:00', 'description' => 'Lidl', 'amount' => -1000,
            'currency' => 'PLN', 'hash' => str_repeat('a', 64), 'status' => 'recorded',
        ]);
    }

    $migration->up();

    expect($both->importAccounts()->pluck('type', 'ynab_id')->all())->toEqual(['acc-r' => 'revolut', 'acc-a' => 'alior'])
        ->and($same->importAccounts()->pluck('type', 'ynab_id')->all())->toBe(['acc-x' => 'revolut'])
        ->and($both->cardTransactions()->sole()->only(['ynab_account_id', 'status']))->toBe(['ynab_account_id' => 'acc-r', 'status' => 'recorded'])
        ->and($none->cardTransactions()->sole()->ynab_account_id)->toBe('')
        ->and($both->settings()->count() + $same->settings()->count())->toBe(0);
});
