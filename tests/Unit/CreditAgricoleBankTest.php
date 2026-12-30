<?php

use App\Models\CardTransaction;
use App\Services\CardImport\Banks\Banks;
use App\Services\CardImport\Banks\CreditAgricoleBank;
use App\Services\CardImport\ExtractedTransaction;

function creditAgricoleRow(string $merchant, string $status = 'completed'): ExtractedTransaction
{
    return (new CreditAgricoleBank)->parse(['transactions' => [
        ['date' => '2026-12-29', 'merchant' => $merchant, 'amount' => '-168.42', 'status' => $status],
    ]])[0];
}

it('is registered', function () {
    expect(Banks::get('credit_agricole'))->toBeInstanceOf(CreditAgricoleBank::class);
});

it('parses rows and skips unusable ones', function () {
    $rows = (new CreditAgricoleBank)->parse(['transactions' => [
        ['date' => '2026-12-29', 'merchant' => 'cinema-city.pl  WARSZAWA', 'amount' => '-17.10', 'status' => 'pending'],
        ['date' => '2026-12-29', 'merchant' => 'LIDL 2387 Zory 5167 45** **** 3338', 'amount' => '-168.42', 'status' => 'completed'],
        ['date' => '2026-12-13', 'merchant' => 'Revolut Bank UAB Konstitucijos 21B …', 'amount' => '2 000,00', 'status' => 'odd'],
        ['date' => 'wczoraj', 'merchant' => 'X', 'amount' => '-1', 'status' => 'completed'],
        ['date' => '2026-12-13', 'merchant' => '', 'amount' => '-1', 'status' => 'completed'],
        ['date' => '2026-12-13', 'merchant' => 'X', 'amount' => 'abc', 'status' => 'completed'],
        ['date' => '2026-12-13', 'merchant' => 'X', 'amount' => '0.00', 'status' => 'completed'],
        'junk',
    ]]);

    expect($rows)->toHaveCount(3)
        ->and(array_column($rows, 'description'))->toBe(['cinema-city.pl WARSZAWA', 'LIDL 2387 Zory', 'Revolut Bank UAB Konstitucijos 21B'])
        ->and(array_column($rows, 'amount'))->toBe([-17100, -168420, 2000000])
        ->and(array_column($rows, 'status'))->toBe(['pending', 'completed', 'completed'])
        ->and(array_column($rows, 'currency'))->toBe(['PLN', 'PLN', 'PLN'])
        ->and(array_column($rows, 'hasTime'))->toBe([false, false, false])
        ->and($rows[0]->selectedByDefault())->toBeTrue()
        ->and($rows[2]->occurredAt->toDateString())->toBe('2026-12-13');
});

it('returns nothing for a missing list', function () {
    expect((new CreditAgricoleBank)->parse([]))->toBe([]);
});

it('cleans the name', function (string $shown, string $expected) {
    expect(creditAgricoleRow($shown)->description)->toBe($expected);
})->with([
    'whole card number' => ['LIDL 2387 Zory 5167 45** **** 3338', 'LIDL 2387 Zory'],
    'cut in the last digits' => ['LIDL 2387 Zory 5167 45** **** 33…', 'LIDL 2387 Zory'],
    'cut in the asterisks' => ['LIDL 2387 Zory 5167 45** *...', 'LIDL 2387 Zory'],
    'cut before the asterisks' => ['LIDL 2387 Zory 5167 4…', 'LIDL 2387 Zory'],
    'cut address' => ['JAN KOWALSKI UL.POLNA 1 00-0…', 'JAN KOWALSKI UL.POLNA 1 00-0'],
    'merchant number inside' => ['McDonalds 61600631 Zory', 'McDonalds 61600631 Zory'],
    'merchant number at the end' => ['LIDL 2387', 'LIDL 2387'],
    'only a card number' => ['5167 45** **** 3338', '5167 45** **** 3338'],
]);

it('gives a pending row and its booked version the same hash', function () {
    expect(creditAgricoleRow('LIDL 2387 Zory', 'pending')->hash())
        ->toBe(creditAgricoleRow('LIDL 2387 Zory 5167 45** **** 3338')->hash());
});

it('uses the standard import id', function () {
    $hash = creditAgricoleRow('LIDL 2387 Zory')->hash();

    expect((new CardTransaction(['source' => CreditAgricoleBank::KEY, 'hash' => $hash]))->importId())
        ->toBe('SNAB:'.substr($hash, 0, 31));
});
