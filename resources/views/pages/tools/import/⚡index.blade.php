<?php

use App\Models\CardTransaction;
use App\Models\ImportAccount;
use App\Models\LlmUsage;
use App\Services\Anthropic\ScreenshotReader;
use App\Services\CardImport\Banks\Banks;
use App\Services\CardImport\CardImportService;
use App\Services\CardImport\ExtractedTransaction;
use App\Services\CardImport\ExtractionException;
use App\Services\CardImport\ImportAccountNames;
use App\Services\CardImport\TransactionExtractor;
use App\Services\CardImport\YnabExporter;
use App\Services\Ynab\YnabException;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Import: choose an account → upload its bank's screenshots → Claude extracts the transactions → review → store
 * (deduped by hash per account) → send to YNAB. The account's bank type decides the prompt.
 * Screenshots are not kept; only the extracted rows are stored.
 */
new #[Title('Import')] class extends Component {
    use WithFileUploads, WithPagination;

    /** Chosen ImportAccount id ('' = none). Always resolved through the user's own accounts. */
    public string $accountId = '';

    /** The account the rows under review were read for, so switching the selector can't move them. */
    #[Locked]
    public ?int $reviewAccountId = null;

    /** @var list<TemporaryUploadedFile> */
    #[Validate(['screenshots' => ['required', 'array', 'max:10'], 'screenshots.*' => ['image', 'mimes:png,jpg,jpeg,webp,gif', 'max:5120']])]
    public array $screenshots = [];

    /** @var list<array{occurredAt: string, description: string, amount: int, currency: string, originalAmount: int|null, originalCurrency: string|null, status: string, hasTime: bool, occurrence: int, hash: string, wrongCurrency: bool, duplicate: bool, selected: bool}> */
    public array $rows = [];

    /** @var list<string> */
    public array $extractErrors = [];

    public ?string $ynabError = null;

    /** Claude usage of the last extraction (all screenshots, including failed ones). @var array{calls: int, inputTokens: int, outputTokens: int, costMicros: int|null}|null */
    public ?array $lastUsage = null;

    public bool $configured = false;

    public function mount(): void
    {
        $user = Auth::user();
        $this->configured = $user->hasAnthropicApiKey();

        app(ImportAccountNames::class)->fillMissing($user);

        // Preselect the only account, or the one used last.
        $lastUsed = $user->cardTransactions()->latest('id')->value('ynab_account_id');
        $account = $this->accounts->count() === 1 ? $this->accounts->first() : $this->accounts->firstWhere('ynab_id', $lastUsed);
        $this->accountId = (string) $account?->id;
    }

    /** The history below the form follows the selected account. */
    public function updatedAccountId(): void
    {
        $this->ynabError = null;
        $this->resetPage();
    }

    public function extract(): void
    {
        $this->validate();

        $user = Auth::user();
        $account = $this->accounts->firstWhere('id', (int) $this->accountId);
        $bank = $account?->bank();
        if ($account === null || $bank === null) {
            $this->addError('accountId', __('Choose an account first.'));

            return;
        }

        $extractor = app(TransactionExtractor::class);
        $this->extractErrors = [];
        $screenshots = [];
        $usageBefore = (int) $user->llmUsages()->max('id');

        foreach ($this->screenshots as $file) {
            try {
                $mime = (string) $file->getMimeType();
                if (! in_array($mime, ScreenshotReader::MIME_TYPES, true)) {
                    throw new ExtractionException(__('Unsupported image type :type.', ['type' => $mime]));
                }
                $screenshots[] = $extractor->extract($user, $bank, (string) $file->get(), $mime);
            } catch (ExtractionException $e) {
                $this->extractErrors[] = $file->getClientOriginalName().': '.$e->getMessage();
            }
        }

        $service = app(CardImportService::class);
        $found = $service->merge($screenshots);
        $this->reviewAccountId = $account->id;

        $this->rows = array_map(
            fn (array $p): array => [
                ...$p['transaction']->toArray(),
                'wrongCurrency' => $p['transaction']->wrongCurrency(),
                'duplicate' => $p['duplicate'],
                'selected' => ! $p['duplicate'] && $p['transaction']->selectedByDefault(),
            ],
            $service->preview($account, $found),
        );

        $this->screenshots = [];
        $this->lastUsage = $this->usageSince($usageBefore);

        if ($found === [] && $this->extractErrors === []) {
            $this->extractErrors[] = __('No transactions found in the screenshot.');
        }
    }

    public function save(): void
    {
        $account = $this->accounts->firstWhere('id', $this->reviewAccountId);
        if ($account === null) {
            $this->addError('accountId', __('This account is no longer set up for import.'));

            return;
        }

        $selected = array_values(array_map(
            fn (array $row): ExtractedTransaction => ExtractedTransaction::fromArray($row),
            array_filter($this->rows, fn (array $row): bool => $row['selected'] && ! $row['duplicate']),
        ));

        $result = app(CardImportService::class)->store($account, $selected);
        $duplicates = count(array_filter($this->rows, fn (array $row): bool => $row['duplicate']));

        $this->rows = [];
        $this->reviewAccountId = null;
        $this->accountId = (string) $account->id; // send and list the account just imported
        $this->resetPage();

        $message = __(':saved saved, :skipped already imported.', [
            'saved' => $result['saved'],
            'skipped' => $result['skipped'] + $duplicates,
        ]);

        if (! $this->ynabReady) {
            Flux::toast(variant: 'success', text: $message);

            return;
        }

        $this->sendToYnab($message);
    }

    /** Push the selected account's not-yet-recorded transactions to YNAB (also the retry for earlier failures). */
    public function sendToYnab(?string $prefix = null): void
    {
        $this->ynabError = null;

        try {
            $result = app(YnabExporter::class)->export(Auth::user(), $this->selectedYnabId());
        } catch (YnabException $e) {
            $this->ynabError = $e->getMessage();
            if ($prefix !== null) {
                Flux::toast(variant: 'warning', text: $prefix.' '.__('Sending to YNAB failed.'));
            }

            return;
        }

        $sent = __(':sent sent to YNAB.', ['sent' => $result['sent']]);
        if ($result['alreadyInYnab'] > 0) {
            $sent .= ' '.__(':count were already in YNAB.', ['count' => $result['alreadyInYnab']]);
        }

        Flux::toast(variant: 'success', text: trim(($prefix ?? '').' '.$sent));
    }

    /** @return Collection<int, ImportAccount> */
    #[Computed]
    public function accounts(): Collection
    {
        return Auth::user()->importAccounts()->orderBy('name')->get();
    }

    /** YNAB id of the selected account; null when none is selected, which lists all accounts. */
    private function selectedYnabId(): ?string
    {
        return $this->accounts->firstWhere('id', (int) $this->accountId)?->ynab_id;
    }

    /** A YNAB token is set, so Save also sends. */
    #[Computed]
    public function ynabReady(): bool
    {
        return Auth::user()->hasYnabToken();
    }

    #[Computed]
    public function unsentCount(): int
    {
        return app(YnabExporter::class)->pendingCount(Auth::user(), $this->selectedYnabId());
    }

    /** @return array{calls: int, inputTokens: int, outputTokens: int, costMicros: int|null}|null */
    private function usageSince(int $id): ?array
    {
        $usages = Auth::user()->llmUsages()->where('id', '>', $id)->get();
        if ($usages->isEmpty()) {
            return null;
        }

        return [
            'calls' => $usages->count(),
            'inputTokens' => (int) $usages->sum(fn (LlmUsage $u): int => $u->input_tokens + $u->cache_creation_input_tokens + $u->cache_read_input_tokens),
            'outputTokens' => (int) $usages->sum('output_tokens'),
            'costMicros' => $usages->contains(fn (LlmUsage $u): bool => $u->cost_micros === null) ? null : (int) $usages->sum('cost_micros'),
        ];
    }

    public function discard(): void
    {
        $this->rows = [];
        $this->reviewAccountId = null;
        $this->extractErrors = [];
    }

    /** @return LengthAwarePaginator<int, CardTransaction> */
    #[Computed]
    public function saved(): LengthAwarePaginator
    {
        $ynabId = $this->selectedYnabId();

        return Auth::user()->cardTransactions()
            ->when($ynabId !== null, fn ($q) => $q->where('ynab_account_id', $ynabId))
            ->latest('occurred_at')->latest('id')->paginate(25);
    }

    #[Computed]
    public function selectedCount(): int
    {
        return count(array_filter($this->rows, fn (array $row): bool => $row['selected'] && ! $row['duplicate']));
    }
}; ?>

<div class="mx-auto flex w-full max-w-2xl flex-col gap-6">
    @php($money = fn (int $milliunits): string => number_format($milliunits / 1000, 2, '.', ' '))

    <div>
        <flux:heading size="xl" level="1">{{ __('Import') }}</flux:heading>
        <flux:text>{{ __('Upload screenshots of your bank app. New transactions are added to YNAB; each one is imported only once.') }}</flux:text>
    </div>

    @unless ($configured)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('No Anthropic API key set')">
            <flux:callout.text>
                <flux:link :href="route('ai.edit')" wire:navigate>{{ __('Add your API key in Settings → AI.') }}</flux:link>
            </flux:callout.text>
        </flux:callout>
    @endunless

    @if ($this->accounts->isEmpty())
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('No import accounts set up')">
            <flux:callout.text>
                <flux:link :href="route('ynab.edit')" wire:navigate>{{ __('Choose a bank for your YNAB accounts in Settings → YNAB.') }}</flux:link>
            </flux:callout.text>
        </flux:callout>
    @else
        <fieldset class="flex flex-col gap-2" @disabled($rows !== []) data-test="account-select">
            <legend class="mb-2 text-sm font-medium text-zinc-800 dark:text-white">{{ __('Account') }}</legend>
            <div class="grid grid-cols-4 gap-2">
                @foreach ($this->accounts as $account)
                    <label wire:key="account-{{ $account->id }}" @class([
                        'flex min-w-0 flex-col gap-0.5 rounded-[10px] border border-zinc-200 bg-white p-2 sm:p-3 dark:border-zinc-700 dark:bg-zinc-900',
                        'has-checked:border-accent has-checked:ring-1 has-checked:ring-accent has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-accent',
                        'cursor-pointer hover:border-zinc-400 dark:hover:border-zinc-500' => $rows === [],
                        'cursor-not-allowed opacity-50' => $rows !== [],
                    ]) data-test="account-tile">
                        <input type="radio" name="accountId" value="{{ $account->id }}" wire:model.live="accountId" class="sr-only">
                        <span class="text-xs font-medium wrap-anywhere sm:text-sm">{{ $account->displayName() }}</span>
                        @if ($account->bank() !== null && $account->bank()->label() !== $account->displayName())
                            <span class="truncate text-xs text-zinc-500">{{ $account->bank()->label() }}</span>
                        @endif
                    </label>
                @endforeach
            </div>
            <flux:error name="accountId" />
        </fieldset>
    @endif

    {{-- 1. Upload --}}
    @php($ready = $configured && $accountId !== '')
    @if ($rows === [])
        <form wire:submit="extract" x-data="cardImportPaste" x-on:paste.window="handlePaste($event)" class="flex flex-col gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            {{-- Paste: Ctrl/⌘+V anywhere, the box below (phones), or the clipboard button --}}
            <div class="flex flex-col gap-2">
                <flux:label>{{ __('Paste a screenshot') }}</flux:label>
                <textarea
                    rows="2"
                    readonly
                    x-on:input="$el.value = ''"
                    x-on:focus="$el.removeAttribute('readonly')"
                    x-on:blur="$el.setAttribute('readonly', '')"
                    :disabled="busy || {{ $ready ? 'false' : 'true' }}"
                    placeholder="{{ __('Press Ctrl/⌘+V, or tap here and choose Paste') }}"
                    class="w-full resize-none rounded-lg border border-dashed border-zinc-300 bg-zinc-50 px-3 py-4 text-center text-sm text-zinc-500 placeholder:text-zinc-500 focus:border-accent focus:outline-none dark:border-zinc-600 dark:bg-zinc-800"
                    data-test="paste-box"
                ></textarea>
                <template x-if="canReadClipboard">
                    <div>
                        <flux:button size="sm" icon="clipboard" x-on:click="readClipboard()" x-bind:disabled="busy" :disabled="! $ready">
                            {{ __('Paste from clipboard') }}
                        </flux:button>
                    </div>
                </template>
                <flux:text x-show="error" x-text="error" class="text-red-600!"></flux:text>
            </div>

            <flux:separator :text="__('or')" />

            <flux:input type="file" wire:model="screenshots" multiple accept="image/png,image/jpeg,image/webp,image/gif" :label="__('Choose files')" data-test="screenshot-input" />
            <div wire:loading wire:target="screenshots" class="text-sm text-zinc-500">{{ __('Uploading…') }}</div>

            <div class="flex items-center gap-3">
                <flux:button type="submit" variant="primary" icon="sparkles" :disabled="! $ready" wire:loading.attr="disabled" wire:target="extract,screenshots" data-test="extract-button">
                    {{ __('Extract transactions') }}
                </flux:button>
                <span wire:loading wire:target="extract" class="text-sm text-zinc-500">{{ __('Claude is reading the screenshot…') }}</span>
            </div>
        </form>
    @endif

    @if ($lastUsage)
        <flux:text class="text-sm" data-test="extraction-cost">
            {{ trans_choice('{1} Claude read 1 screenshot|[2,*] Claude read :count screenshots', $lastUsage['calls'], ['count' => $lastUsage['calls']]) }}
            · {{ number_format($lastUsage['inputTokens'], 0, '.', ' ') }} {{ __('in') }} / {{ number_format($lastUsage['outputTokens'], 0, '.', ' ') }} {{ __('out tokens') }}
            · <strong>{{ LlmUsage::formatCost($lastUsage['costMicros']) }}</strong>
        </flux:text>
    @endif

    @foreach ($extractErrors as $message)
        <flux:callout variant="danger" icon="x-circle" :heading="$message" />
    @endforeach

    {{-- 2. Review --}}
    @if ($rows !== [])
        <div class="flex flex-col gap-2" data-test="review-list">
            <flux:heading size="lg">{{ __('Review') }}</flux:heading>

            @foreach ($rows as $i => $row)
                <label wire:key="row-{{ $row['hash'] }}-{{ $i }}" @class([
                    'flex items-center gap-3 rounded-[10px] border border-zinc-200 bg-white p-3 dark:border-zinc-700 dark:bg-zinc-900',
                    'opacity-45' => $row['duplicate'] || ! $row['selected'],
                    'cursor-pointer' => ! $row['duplicate'],
                ]) data-test="review-row">
                    <input type="checkbox" class="size-4 shrink-0 accent-accent" wire:model.live="rows.{{ $i }}.selected" @disabled($row['duplicate'])>
                    <div class="min-w-0 flex-1">
                        <div class="flex items-baseline gap-2">
                            <span class="shrink-0 text-xs text-zinc-500">{{ $row['hasTime'] ? $row['occurredAt'] : substr($row['occurredAt'], 0, 10) }}</span>
                            <span class="truncate font-medium">{{ $row['description'] }}</span>
                        </div>
                        <div class="flex flex-wrap items-center gap-2 text-sm">
                            <span @class(['font-semibold', 'text-green-600' => $row['amount'] > 0])>{{ $money($row['amount']) }} {{ $row['currency'] }}</span>
                            @if ($row['originalAmount'] !== null)
                                <span class="text-zinc-500">({{ $money($row['originalAmount']) }} {{ $row['originalCurrency'] }})</span>
                            @endif
                            @if ($row['status'] !== 'completed')
                                <flux:badge size="sm" color="amber">{{ $row['status'] }}</flux:badge>
                            @endif
                            @if ($row['wrongCurrency'])
                                <flux:badge size="sm" color="red">{{ __('not PLN — check the amount') }}</flux:badge>
                            @endif
                            @if ($row['duplicate'])
                                <flux:badge size="sm" color="zinc">{{ __('already imported') }}</flux:badge>
                            @endif
                        </div>
                    </div>
                </label>
            @endforeach

            <div class="flex justify-end gap-2 pt-2">
                <flux:button variant="ghost" wire:click="discard">{{ __('Discard') }}</flux:button>
                <flux:button variant="primary" wire:click="save" :disabled="$this->selectedCount === 0" data-test="save-button">
                    @if ($this->ynabReady)
                        {{ trans_choice('{0} Nothing to save|{1} Save & send 1 to YNAB|[2,*] Save & send :count to YNAB', $this->selectedCount, ['count' => $this->selectedCount]) }}
                    @else
                        {{ trans_choice('{0} Nothing to save|{1} Save 1 transaction|[2,*] Save :count transactions', $this->selectedCount, ['count' => $this->selectedCount]) }}
                    @endif
                </flux:button>
            </div>
        </div>
    @endif

    {{-- 3. Stored --}}
    <div class="flex flex-col gap-2">
        <div class="flex items-center justify-between gap-3">
            <flux:heading size="lg">{{ __('Imported transactions') }}</flux:heading>
            @if ($this->unsentCount > 0)
                <flux:button size="sm" icon="arrow-up-tray" wire:click="sendToYnab" :disabled="! $this->ynabReady" data-test="send-to-ynab">
                    {{ trans_choice('{1} Send 1 to YNAB|[2,*] Send :count to YNAB', $this->unsentCount, ['count' => $this->unsentCount]) }}
                </flux:button>
            @endif
        </div>

        @if ($ynabError)
            <flux:callout variant="danger" icon="x-circle" :heading="$ynabError" data-test="ynab-error">
                <x-slot name="actions">
                    <flux:button wire:click="sendToYnab" size="sm">{{ __('Retry sending') }}</flux:button>
                </x-slot>
            </flux:callout>
        @elseif ($this->unsentCount > 0 && ! $this->ynabReady)
            <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('Not sent to YNAB yet')">
                <flux:callout.text>
                    <flux:link :href="route('ynab.edit')" wire:navigate>{{ __('Set a YNAB token in Settings → YNAB.') }}</flux:link>
                </flux:callout.text>
            </flux:callout>
        @endif

        @php($accountNames = $this->accounts->mapWithKeys(fn (ImportAccount $a): array => [$a->ynab_id => $a->displayName()]))
        @forelse ($this->saved as $tx)
            <div wire:key="saved-{{ $tx->id }}" class="flex items-center justify-between gap-3 border-b border-zinc-200 py-2 dark:border-zinc-700" data-test="saved-row">
                <div class="min-w-0">
                    <div class="truncate font-medium">{{ $tx->description }}</div>
                    <div class="text-xs text-zinc-500">{{ $tx->occurred_at->format(Banks::get($tx->source)?->hasTime() === false ? 'Y-m-d' : 'Y-m-d H:i') }}@if ($accountNames->has($tx->ynab_account_id)) · {{ $accountNames[$tx->ynab_account_id] }}@endif</div>
                </div>
                <div class="flex shrink-0 items-center gap-2 text-sm">
                    <span @class(['font-semibold', 'text-green-600' => $tx->amount > 0])>{{ $money($tx->amount) }} {{ $tx->currency }}</span>
                    <flux:badge size="sm" :color="$tx->status === CardTransaction::STATUS_RECORDED ? 'green' : 'blue'">{{ $tx->status === CardTransaction::STATUS_RECORDED ? __('in YNAB') : __('not sent') }}</flux:badge>
                </div>
            </div>
        @empty
            <flux:text>{{ __('Nothing imported yet.') }}</flux:text>
        @endforelse

        {{ $this->saved->links() }}
    </div>
</div>
