<?php

namespace App\Services\CardImport\Banks;

use App\Services\CardImport\ExtractedTransaction;

/** A bank app whose transaction-list screenshots can be imported: its prompt, reply schema and parser. */
interface Bank
{
    /** Stored in import_accounts.type and card_transactions.source, so never change it. */
    public function key(): string;

    public function label(): string;

    /** Whether rows show a time. Without one, identical rows on a day are told apart by their occurrence number. */
    public function hasTime(): bool;

    public function systemPrompt(): string;

    /** @return array<string, mixed> strict JSON schema of the reply */
    public function schema(): array;

    /**
     * Turn the structured response into DTOs. Rows that can't be parsed are skipped.
     *
     * @param  array<mixed>  $data
     * @return list<ExtractedTransaction>
     */
    public function parse(array $data): array;
}
