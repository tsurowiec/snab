<?php

use App\Models\CardTransaction;
use App\Models\ImportAccount;
use App\Services\CardImport\CardImportService;
use App\Services\CardImport\ExtractedTransaction;
use Carbon\CarbonImmutable;

function extracted(string $at = '2026-11-15 14:32', string $description = 'Lidl', int $amount = -42500, string $currency = 'PLN'): ExtractedTransaction
{
    return new ExtractedTransaction(CarbonImmutable::parse($at), $description, $amount, $currency);
}

function aliorRow(string $date = '2026-11-15', string $description = 'Lidl', int $amount = -42500): ExtractedTransaction
{
    return new ExtractedTransaction(CarbonImmutable::parse($date), $description, $amount, 'PLN', hasTime: false);
}

beforeEach(function () {
    $this->account = ImportAccount::factory()->create();
    $this->user = $this->account->user;
});

it('flags rows that are already stored or repeated in the batch', function () {
    app(CardImportService::class)->store($this->account, [extracted()]);

    $preview = app(CardImportService::class)->preview($this->account, [
        extracted(description: 'LIDL '),  // same as stored
        extracted(at: '2026-11-15 18:00'), // new
        extracted(at: '2026-11-15 18:00'), // repeat within the batch
    ]);

    expect(array_column($preview, 'duplicate'))->toBe([true, false, true]);
});

it('stores new rows once and reports skipped ones', function () {
    $service = app(CardImportService::class);

    expect($service->store($this->account, [extracted(), extracted(at: '2026-11-14 10:00')]))->toBe(['saved' => 2, 'skipped' => 0])
        ->and($service->store($this->account, [extracted(), extracted(at: '2026-11-13 10:00')]))->toBe(['saved' => 1, 'skipped' => 1])
        ->and($this->user->cardTransactions()->count())->toBe(3);

    $tx = $this->user->cardTransactions()->oldest('occurred_at')->first();
    expect($tx->status)->toBe(CardTransaction::STATUS_NEW)
        ->and($tx->occurred_at->format('Y-m-d H:i'))->toBe('2026-11-13 10:00');
});

it('lets two users store the same transaction', function () {
    $other = ImportAccount::factory()->create(['ynab_id' => $this->account->ynab_id]);
    $service = app(CardImportService::class);

    $service->store($this->account, [extracted()]);

    expect($service->store($other, [extracted()]))->toBe(['saved' => 1, 'skipped' => 0])
        ->and($service->preview($other, [extracted()])[0]['duplicate'])->toBeTrue();
});

it('imports the same transaction into two accounts of one user', function () {
    $other = ImportAccount::factory()->for($this->user)->create();
    $service = app(CardImportService::class);
    $service->store($this->account, [extracted()]);

    expect($service->preview($other, [extracted()])[0]['duplicate'])->toBeFalse()
        ->and($service->store($other, [extracted()])['saved'])->toBe(1)
        ->and($this->user->cardTransactions()->orderBy('id')->pluck('ynab_account_id')->all())->toBe([$this->account->ynab_id, $other->ynab_id]);
});

it('collapses overlapping rows with a time, newest first', function () {
    $merged = app(CardImportService::class)->merge([
        [extracted(at: '2026-11-14 10:00'), extracted()],
        [extracted(), extracted()],
    ]);

    expect(array_map(fn ($r) => $r->occurredAt->format('Y-m-d H:i'), $merged))->toBe(['2026-11-15 14:32', '2026-11-14 10:00']);
});

it('keeps equal same-day purchases of a bank without times, but not overlaps', function () {
    $account = ImportAccount::factory()->alior()->create();
    $service = app(CardImportService::class);

    $first = $service->merge([[aliorRow(), aliorRow()], [aliorRow(description: ' LIDL ')]]);
    expect(array_column(array_map(fn ($r) => $r->toArray(), $first), 'occurrence'))->toBe([1, 2])
        ->and($service->store($account, $first)['saved'])->toBe(2)
        ->and($account->user->cardTransactions()->get()->map->importId()->unique())->toHaveCount(2)
        ->and($account->user->cardTransactions()->first()->source)->toBe('alior');

    // A later screenshot with a third copy only adds that one, also after a trip through the browser.
    $again = array_map(fn ($r) => ExtractedTransaction::fromArray($r->toArray()), $service->merge([[aliorRow(), aliorRow(), aliorRow()]]));
    expect(array_column($service->preview($account, $again), 'duplicate'))->toBe([true, true, false]);
});
