<?php

namespace App\Services\CardImport\Banks;

use App\Services\Anthropic\ScreenshotReader;
use App\Services\CardImport\ExtractedTransaction;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/** Crédit Agricole (Poland) account in PLN. Rows show only the date, no time. */
class CreditAgricoleBank implements Bank
{
    public const KEY = 'credit_agricole';

    private const STATUSES = ['completed', 'pending'];

    private const SYSTEM = <<<'TXT'
        You read screenshots of the Crédit Agricole app's (Poland) transaction list ("Moje transakcje") and return the
        transactions as JSON.

        Layout: the list is grouped by day. Each group starts with a header holding a weekday, "Dzisiaj" or "Wczoraj",
        followed by the full date, e.g. "Niedziela 13.12.2026" (DD.MM.YYYY: day first, so 01.11.2026 is 1 November).
        Under each header are rows. Each row has:
        - a round icon on the left, with a small padlock when the transaction is pending;
        - the merchant or counterparty on the first line, e.g. "LIDL 2387 Zory 5167 45** **** 3338". Long names are
          cut off with "…";
        - under it, in smaller and lighter text, a category ("Artykuły spożywcze", "Przychody - inne") or
          "Oczekuje na księgowanie" (pending);
        - on the right, the amount: "-168,42 PLN" for outgoing, "2 000,00 PLN" in green WITHOUT a plus sign for
          incoming (comma decimals, spaces between thousands).

        Rules:
        - Return every transaction row that is fully visible. Skip rows cut off at the top or bottom edge, and skip
          anything that is not a transaction (search field, filters, balances, buttons, "Aby zobaczyć więcej transakcji").
        - date: the date in the row's group header as YYYY-MM-DD. If a header shows no full date, resolve it with the
          "today" date given by the user, in the most recent past occurrence of that day (never in the future). If a
          row is above the first visible header, skip it.
        - merchant: the first line exactly as shown, including numbers, asterisks and a trailing "…". Never complete a
          name that is cut off, and never use the second line.
        - amount: the PLN amount as a decimal string with a dot and no thousands separators, signed: an amount shown
          with a minus is negative, one without a sign is positive. "-168,42 PLN" → "-168.42", "2 000,00 PLN" →
          "2000.00". If a foreign-currency amount is also shown, use the PLN one.
        - status: "pending" when the second line says "Oczekuje na księgowanie", otherwise "completed".
        - If the image is not a Crédit Agricole transaction list, return an empty list.
        TXT;

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Crédit Agricole';
    }

    public function hasTime(): bool
    {
        return false;
    }

    public function systemPrompt(): string
    {
        return self::SYSTEM;
    }

    public function parse(array $data): array
    {
        $rows = is_array($data['transactions'] ?? null) ? $data['transactions'] : [];
        $result = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            try {
                $date = CarbonImmutable::createFromFormat('!Y-m-d', (string) ($row['date'] ?? ''));
            } catch (InvalidFormatException) {
                continue;
            }
            $amount = ScreenshotReader::milliunits($row['amount'] ?? null);
            $merchant = $this->cleanName((string) ($row['merchant'] ?? ''));

            if (! $date instanceof CarbonImmutable || $amount === null || $amount === 0 || $merchant === '') {
                continue;
            }

            $result[] = new ExtractedTransaction(
                occurredAt: $date,
                description: $merchant,
                amount: $amount,
                currency: ExtractedTransaction::ACCOUNT_CURRENCY,
                status: in_array($row['status'] ?? null, self::STATUSES, true) ? $row['status'] : 'completed',
                hasTime: false,
            );
        }

        return $result;
    }

    /**
     * Drop the masked card number ("5167 45** **** 3338") and the "…" of a cut-off name. The card number is only added
     * once a transaction is booked, so keeping it would give the pending and the booked row different hashes.
     */
    private function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        $clean = (string) preg_replace([
            '/(?:^| )\d{4} ?\d{2}\*[* ]*\d{0,4} ?(?:…|\.{3})?$/u', // whole, or cut off after the first asterisk
            '/(?:^| )\d{4} \d{1,2} ?(?:…|\.{3})$/u',               // cut off before the asterisks
            '/ ?(?:…|\.{3})$/u',
        ], '', $name);

        return $clean !== '' ? $clean : $name;
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'transactions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                            'merchant' => ['type' => 'string'],
                            'amount' => ['type' => 'string', 'description' => 'Signed PLN decimal, e.g. -42.50'],
                            'status' => ['type' => 'string', 'enum' => self::STATUSES],
                        ],
                        'required' => ['date', 'merchant', 'amount', 'status'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['transactions'],
            'additionalProperties' => false,
        ];
    }
}
