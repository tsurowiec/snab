<?php

use App\Models\CardTransaction;
use App\Services\CardImport\Banks\AliorBank;

it('parses rows and skips unusable ones', function () {
    $rows = (new AliorBank)->parse(['transactions' => [
        ['date' => '2026-11-20', 'merchant' => '  Biedronka   1234 ', 'amount' => '-1 234,50'],
        ['date' => '2026-11-19', 'merchant' => 'Pracodawca', 'amount' => '5000.00'],
        ['date' => 'yesterday', 'merchant' => 'X', 'amount' => '-1'],
        ['date' => '2026-11-19', 'merchant' => '', 'amount' => '-1'],
        ['date' => '2026-11-19', 'merchant' => 'X', 'amount' => 'abc'],
        ['date' => '2026-11-19', 'merchant' => 'X', 'amount' => '0.00'],
        'junk',
    ]]);

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->description)->toBe('Biedronka 1234')
        ->and($rows[0]->amount)->toBe(-1234500)
        ->and($rows[0]->currency)->toBe('PLN')
        ->and($rows[0]->hasTime)->toBeFalse()
        ->and($rows[0]->occurredAt->toDateString())->toBe('2026-11-20')
        ->and($rows[1]->amount)->toBe(5000000);
});

it('returns nothing for a missing list', function () {
    expect((new AliorBank)->parse([]))->toBe([]);
});

it('keeps the import id of the former Alior payees tool', function () {
    $row = (new AliorBank)->parse(['transactions' => [['date' => '2026-11-20', 'merchant' => ' LIDL ', 'amount' => '-1.00']]])[0];
    $tx = new CardTransaction(['source' => AliorBank::KEY, 'hash' => $row->hash()]);

    expect($tx->importId())->toBe('SNAB:A:'.substr(hash('sha256', '2026-11-20|-1000|lidl'), 0, 29))
        ->and(strlen($tx->importId()))->toBe(36);
});
