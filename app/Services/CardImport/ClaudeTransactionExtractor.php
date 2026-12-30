<?php

namespace App\Services\CardImport;

use App\Models\LlmUsage;
use App\Models\User;
use App\Services\Anthropic\ScreenshotReader;
use App\Services\CardImport\Banks\Bank;
use Carbon\CarbonImmutable;

/** Sends a screenshot to Claude with the bank's prompt and gets the transactions back as structured JSON. */
class ClaudeTransactionExtractor implements TransactionExtractor
{
    public function __construct(private readonly ScreenshotReader $reader) {}

    public function extract(User $user, Bank $bank, string $imageBytes, string $mimeType): array
    {
        return $bank->parse($this->reader->read(
            $user,
            LlmUsage::FEATURE_CARD_IMPORT,
            $bank->systemPrompt(),
            'Today is '.CarbonImmutable::now()->format('l, Y-m-d').'. Extract the transactions.',
            $bank->schema(),
            $imageBytes,
            $mimeType,
        ));
    }
}
