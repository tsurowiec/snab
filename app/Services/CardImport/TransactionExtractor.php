<?php

namespace App\Services\CardImport;

use App\Models\User;
use App\Services\CardImport\Banks\Bank;

/** Reads transactions from a screenshot of the given bank's app. Bound to ClaudeTransactionExtractor; tests bind a fake. */
interface TransactionExtractor
{
    /**
     * @return list<ExtractedTransaction>
     *
     * @throws ExtractionException
     */
    public function extract(User $user, Bank $bank, string $imageBytes, string $mimeType): array;
}
