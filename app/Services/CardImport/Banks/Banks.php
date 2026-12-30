<?php

namespace App\Services\CardImport\Banks;

/** All supported banks. To add one, write a Bank class and list it here. */
final class Banks
{
    /** @return array<string, Bank> keyed by Bank::key() */
    public static function all(): array
    {
        return [
            RevolutBank::KEY => new RevolutBank,
            AliorBank::KEY => new AliorBank,
            CreditAgricoleBank::KEY => new CreditAgricoleBank,
        ];
    }

    public static function get(string $key): ?Bank
    {
        return self::all()[$key] ?? null;
    }
}
