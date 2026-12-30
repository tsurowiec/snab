<?php

use App\Models\CardTransaction;
use App\Models\Setting;
use App\Models\User;
use App\Services\CardImport\YnabExporter;
use App\Services\Ynab\YnabException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->user = User::factory()->withYnabToken()->create();
    $this->user->setSetting(Setting::YNAB_PLAN_ID, 'plan-1');
});

function cardTx(User $user, array $attributes = []): CardTransaction
{
    return CardTransaction::factory()->for($user)->create($attributes);
}

it('creates unapproved, uncleared YNAB transactions with an import id', function () {
    fakeApis();
    $tx = cardTx($this->user, ['occurred_at' => '2026-11-15 14:32', 'description' => 'Booking.com', 'amount' => -1234560, 'original_amount' => -285000, 'original_currency' => 'EUR']);

    expect(app(YnabExporter::class)->export($this->user))->toBe(['sent' => 1, 'alreadyInYnab' => 0]);

    Http::assertSent(fn (Request $r) => $r->method() === 'POST'
        && str_ends_with($r->url(), '/plans/plan-1/transactions')
        && $r['transactions'] === [[
            'account_id' => 'acc-revolut',
            'date' => '2026-11-15',
            'amount' => -1234560,
            'payee_name' => 'Booking.com',
            'memo' => null,
            'cleared' => 'uncleared',
            'approved' => false,
            'import_id' => $tx->importId(),
        ]]);

    expect($tx->fresh()->status)->toBe(CardTransaction::STATUS_RECORDED)
        ->and($tx->fresh()->ynab_transaction_id)->toBe('ynab-0')
        ->and(strlen($tx->importId()))->toBeLessThanOrEqual(36);
});

it('only sends transactions that are not in YNAB yet', function () {
    fakeApis();
    cardTx($this->user, ['status' => CardTransaction::STATUS_RECORDED]);
    cardTx($this->user);

    $exporter = app(YnabExporter::class);

    expect($exporter->export($this->user)['sent'])->toBe(1)
        ->and($exporter->export($this->user))->toBe(['sent' => 0, 'alreadyInYnab' => 0]);

    Http::assertSentCount(1);
});

it('treats YNAB duplicate import ids as already recorded', function () {
    $tx = cardTx($this->user);
    fakeApis(duplicateImportIds: [$tx->importId()]);

    expect(app(YnabExporter::class)->export($this->user))->toBe(['sent' => 0, 'alreadyInYnab' => 1])
        ->and($tx->fresh()->status)->toBe(CardTransaction::STATUS_RECORDED);
});

it('sends each transaction to the account it was imported into', function () {
    fakeApis();
    cardTx($this->user, ['ynab_account_id' => 'acc-a', 'description' => 'A']);
    cardTx($this->user, ['ynab_account_id' => 'acc-b', 'description' => 'B', 'source' => 'alior']);

    expect(app(YnabExporter::class)->export($this->user)['sent'])->toBe(2);

    foreach (['acc-a' => 'A', 'acc-b' => 'B'] as $account => $payee) {
        Http::assertSent(fn (Request $r) => count($r['transactions']) === 1
            && $r['transactions'][0]['account_id'] === $account
            && $r['transactions'][0]['payee_name'] === $payee);
    }
});

it('still sends the other accounts when YNAB refuses one', function () {
    Http::fake(fn (Request $r) => $r['transactions'][0]['account_id'] === 'acc-a'
        ? Http::response(['error' => ['detail' => 'account closed']], 400)
        : Http::response(['data' => ['transactions' => [[...$r['transactions'][0], 'id' => 'y1']], 'duplicate_import_ids' => []]], 201));
    $refused = cardTx($this->user, ['ynab_account_id' => 'acc-a']);
    $sent = cardTx($this->user, ['ynab_account_id' => 'acc-b']);

    expect(fn () => app(YnabExporter::class)->export($this->user))->toThrow(YnabException::class, 'account closed')
        ->and($refused->fresh()->status)->toBe(CardTransaction::STATUS_NEW)
        ->and($sent->fresh()->status)->toBe(CardTransaction::STATUS_RECORDED);
});

it('never sends transactions without an account', function () {
    cardTx($this->user, ['ynab_account_id' => '']);

    expect(app(YnabExporter::class)->pendingCount($this->user))->toBe(0)
        ->and(app(YnabExporter::class)->export($this->user))->toBe(['sent' => 0, 'alreadyInYnab' => 0]);
    Http::assertNothingSent();
});

it('keeps transactions unsent when YNAB fails', function () {
    Http::fake(['*' => Http::response(['error' => ['id' => '500', 'name' => 'internal', 'detail' => 'boom']], 500)]);
    $tx = cardTx($this->user);

    expect(fn () => app(YnabExporter::class)->export($this->user))->toThrow(YnabException::class, 'boom')
        ->and($tx->fresh()->status)->toBe(CardTransaction::STATUS_NEW);
});
