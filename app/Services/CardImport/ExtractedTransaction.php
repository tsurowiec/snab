<?php

namespace App\Services\CardImport;

use App\Models\CardTransaction;
use Carbon\CarbonImmutable;

/** One transaction row read from a screenshot. Amounts are milliunits (negative = spending). */
final readonly class ExtractedTransaction
{
    public const STATUSES = ['completed', 'pending', 'declined', 'reverted'];

    /** Imported accounts are always in PLN; any other currency is the original amount of a foreign purchase. */
    public const ACCOUNT_CURRENCY = 'PLN';

    public function __construct(
        public CarbonImmutable $occurredAt,
        public string $description,
        public int $amount,
        public string $currency,
        public ?int $originalAmount = null,
        public ?string $originalCurrency = null,
        public string $status = 'completed',
        public bool $hasTime = true,
        public int $occurrence = 1,
    ) {}

    public function hash(): string
    {
        return $this->hasTime
            ? CardTransaction::hashFor($this->occurredAt, $this->amount, $this->currency, $this->description)
            : CardTransaction::hashForDate($this->occurredAt, $this->amount, $this->description, $this->occurrence);
    }

    /** The Nth identical row of a day. Only affects the hash of rows without a time. */
    public function withOccurrence(int $occurrence): self
    {
        return new self(
            $this->occurredAt, $this->description, $this->amount, $this->currency,
            $this->originalAmount, $this->originalCurrency, $this->status, $this->hasTime, $occurrence,
        );
    }

    /** Declined/reverted rows never moved money, and a non-PLN main amount is a misread, so neither is selected by default. */
    public function selectedByDefault(): bool
    {
        return in_array($this->status, ['completed', 'pending'], true) && ! $this->wrongCurrency();
    }

    public function wrongCurrency(): bool
    {
        return $this->currency !== self::ACCOUNT_CURRENCY;
    }

    /**
     * @return array{occurredAt: string, description: string, amount: int, currency: string, originalAmount: int|null, originalCurrency: string|null, status: string, hasTime: bool, occurrence: int, hash: string}
     */
    public function toArray(): array
    {
        return [
            'occurredAt' => $this->occurredAt->format('Y-m-d H:i'),
            'description' => $this->description,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'originalAmount' => $this->originalAmount,
            'originalCurrency' => $this->originalCurrency,
            'status' => $this->status,
            'hasTime' => $this->hasTime,
            'occurrence' => $this->occurrence,
            'hash' => $this->hash(),
        ];
    }

    /**
     * @param  array{occurredAt: string, description: string, amount: int, currency: string, originalAmount?: int|null, originalCurrency?: string|null, status?: string, hasTime?: bool, occurrence?: int}  $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            occurredAt: CarbonImmutable::createFromFormat('Y-m-d H:i', $row['occurredAt']) ?: throw new \InvalidArgumentException('Bad date'),
            description: $row['description'],
            amount: $row['amount'],
            currency: $row['currency'],
            originalAmount: $row['originalAmount'] ?? null,
            originalCurrency: $row['originalCurrency'] ?? null,
            status: $row['status'] ?? 'completed',
            hasTime: $row['hasTime'] ?? true,
            occurrence: $row['occurrence'] ?? 1,
        );
    }
}
