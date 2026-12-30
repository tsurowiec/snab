<?php

use App\Models\CardTransaction;
use App\Models\ImportAccount;
use App\Models\User;
use App\Services\CardImport\Banks\Bank;
use App\Services\CardImport\ExtractedTransaction;
use App\Services\CardImport\ExtractionException;
use App\Services\CardImport\TransactionExtractor;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/** @param list<ExtractedTransaction>|ExtractionException $result */
function fakeExtractor(array|ExtractionException $result): void
{
    app()->instance(TransactionExtractor::class, new class($result) implements TransactionExtractor
    {
        public int $calls = 0;

        /** @var list<string> */
        public array $banks = [];

        /** @param list<ExtractedTransaction>|ExtractionException $result */
        public function __construct(private array|ExtractionException $result) {}

        public function extract(User $user, Bank $bank, string $imageBytes, string $mimeType): array
        {
            $this->calls++;
            $this->banks[] = $bank->key();
            $user->llmUsages()->create(['feature' => 'card_import', 'model' => 'claude-sonnet-5-5', 'input_tokens' => 3000, 'output_tokens' => 1000, 'cost_micros' => 16000]);
            if ($this->result instanceof ExtractionException) {
                throw $this->result;
            }

            return $this->result;
        }
    });
}

function screenshotRows(): array
{
    return [
        new ExtractedTransaction(CarbonImmutable::parse('2026-11-15 14:32'), 'Lidl', -42500, 'PLN'),
        new ExtractedTransaction(CarbonImmutable::parse('2026-11-15 09:10'), 'Booking.com', -1234560, 'PLN', -285000, 'EUR'),
        new ExtractedTransaction(CarbonImmutable::parse('2026-11-14 20:00'), 'Netflix', -60000, 'PLN', status: 'declined'),
    ];
}

beforeEach(function () {
    $this->user = User::factory()->withAnthropicKey()->create();
    $this->account = ImportAccount::factory()->for($this->user)->create(['ynab_id' => 'acc-revolut', 'name' => 'Revolut CC']);
});

it('redirects guests to login', function () {
    $this->get(route('import.index'))->assertRedirect(route('login'));
});

it('warns when no API key is set', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('pages::tools.import.index')
        ->assertSee('No Anthropic API key set');
});

it('extracts, reviews and saves only the selected new rows', function () {
    fakeExtractor(screenshotRows());

    $page = Livewire::actingAs($this->user)
        ->test('pages::tools.import.index')
        ->set('screenshots', [UploadedFile::fake()->image('revolut.png')])
        ->call('extract')
        ->assertHasNoErrors()
        ->assertSee('Lidl')
        ->assertSee('-1 234.56 PLN')
        ->assertSee('(-285.00 EUR)')
        ->assertSee('declined')
        ->assertSee('Save 2 transactions')
        ->assertSee('Claude read 1 screenshot')
        ->assertSee('$0.0160');

    expect(array_column($page->get('rows'), 'selected'))->toBe([true, true, false]);

    $page->call('save')->assertSet('rows', []);

    expect($this->user->cardTransactions()->pluck('description')->sort()->values()->all())->toBe(['Booking.com', 'Lidl']);
});

it('marks rows that were already imported', function () {
    fakeExtractor(screenshotRows());

    $upload = fn () => Livewire::actingAs($this->user)
        ->test('pages::tools.import.index')
        ->set('screenshots', [UploadedFile::fake()->image('revolut.png')])
        ->call('extract');

    $upload()->call('save');

    $second = $upload()->assertSee('already imported')->assertSee('Nothing to save');
    expect(array_column($second->get('rows'), 'duplicate'))->toBe([true, true, false]);

    $second->call('save');
    expect($this->user->cardTransactions()->count())->toBe(2);
});

it('shows extraction errors', function () {
    fakeExtractor(new ExtractionException('Claude declined to read this image.'));

    Livewire::actingAs($this->user)
        ->test('pages::tools.import.index')
        ->set('screenshots', [UploadedFile::fake()->image('revolut.png')])
        ->call('extract')
        ->assertSee('revolut.png: Claude declined to read this image.')
        ->assertSet('rows', []);
});

it('rejects non-image uploads', function () {
    fakeExtractor([]);

    Livewire::actingAs($this->user)
        ->test('pages::tools.import.index')
        ->set('screenshots', [UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])
        ->call('extract')
        ->assertHasErrors('screenshots.0');
});

it('lists imported transactions', function () {
    $this->user->cardTransactions()->create([
        'ynab_account_id' => 'acc-revolut', 'occurred_at' => '2026-11-10 12:00', 'description' => 'Old coffee', 'amount' => -12000, 'currency' => 'PLN', 'hash' => str_repeat('a', 64),
    ]);

    Livewire::actingAs($this->user)
        ->test('pages::tools.import.index')
        ->assertSee('Paste a screenshot')
        ->assertSeeHtml('x-data="cardImportPaste"')
        ->assertSee('Old coffee')
        ->assertSee('-12.00 PLN');
});

it('shows each transaction once when screenshots overlap', function () {
    fakeExtractor(screenshotRows());

    $page = Livewire::actingAs($this->user)
        ->test('pages::tools.import.index')
        ->set('screenshots', [UploadedFile::fake()->image('a.png'), UploadedFile::fake()->image('b.png')])
        ->call('extract');

    expect($page->get('rows'))->toHaveCount(3)
        ->and(array_column($page->get('rows'), 'duplicate'))->toBe([false, false, false]);
});

it('starts each extraction with no leftover screenshots', function () {
    fakeExtractor(screenshotRows());

    Livewire::actingAs($this->user)
        ->test('pages::tools.import.index')
        ->set('screenshots', [UploadedFile::fake()->image('a.png')])
        ->call('extract')
        ->assertSet('screenshots', [])
        ->call('save')
        ->set('screenshots', [UploadedFile::fake()->image('b.png')])
        ->call('extract')
        ->assertSee('already imported')
        ->tap(fn ($page) => expect($page->get('rows'))->toHaveCount(3));
});

describe('sending to YNAB', function () {
    beforeEach(function () {
        $this->user = User::factory()->withAnthropicKey()->withYnabToken()->create();
        ImportAccount::factory()->for($this->user)->create(['ynab_id' => 'acc-revolut']);
    });

    it('sends saved transactions to YNAB in the same step', function () {
        fakeExtractor(screenshotRows());
        fakeApis();

        Livewire::actingAs($this->user)
            ->test('pages::tools.import.index')
            ->set('screenshots', [UploadedFile::fake()->image('revolut.png')])
            ->call('extract')
            ->assertSee('Save & send 2 to YNAB')
            ->call('save')
            ->assertSet('ynabError', null)
            ->assertSee('in YNAB');

        expect($this->user->cardTransactions()->where('status', 'recorded')->count())->toBe(2);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && count($r['transactions']) === 2);
    });

    it('shows the YNAB error and retries', function () {
        fakeExtractor(screenshotRows());
        $ynabDown = true;
        Http::fake(function ($request) use (&$ynabDown) {
            if ($ynabDown) {
                return Http::response(['error' => ['detail' => 'YNAB is down']], 503);
            }

            return Http::response(['data' => [
                'transactions' => collect($request['transactions'])->map(fn (array $t, int $i) => [...$t, 'id' => "y{$i}"])->all(),
                'duplicate_import_ids' => [],
            ]], 201);
        });

        $page = Livewire::actingAs($this->user)
            ->test('pages::tools.import.index')
            ->set('screenshots', [UploadedFile::fake()->image('revolut.png')])
            ->call('extract')
            ->call('save')
            ->assertSee('YNAB is down')
            ->assertSee('Send 2 to YNAB');

        expect($this->user->cardTransactions()->count())->toBe(2); // saved locally anyway

        $ynabDown = false;
        $page->call('sendToYnab')->assertSet('ynabError', null)->assertDontSee('Send 2 to YNAB');

        expect($this->user->cardTransactions()->where('status', 'new')->count())->toBe(0);
    });
});

it('asks to set up YNAB when transactions are not sent', function () {
    CardTransaction::factory()->for($this->user)->create();

    Livewire::actingAs($this->user)
        ->test('pages::tools.import.index')
        ->assertSee('Not sent to YNAB yet')
        ->assertSee('not sent');
});

it('marks rows whose main amount is not PLN', function () {
    fakeExtractor([new ExtractedTransaction(CarbonImmutable::parse('2026-11-15 14:32'), 'Shop', -10000, 'EUR')]);

    $page = Livewire::actingAs($this->user)
        ->test('pages::tools.import.index')
        ->set('screenshots', [UploadedFile::fake()->image('revolut.png')])
        ->call('extract')
        ->assertSee('not PLN');

    expect($page->get('rows')[0]['selected'])->toBeFalse();
});

it('redirects the old tool URLs', function (string $url) {
    $this->actingAs($this->user)->get($url)->assertRedirect('/import');
})->with(['/card-import', '/alior-payees']);

describe('choosing the account', function () {
    it('links to the settings when no account is set up', function () {
        $this->account->delete();

        Livewire::actingAs($this->user)
            ->test('pages::tools.import.index')
            ->assertSee('No import accounts set up')
            ->assertSet('accountId', '');
    });

    it('preselects the only account', function () {
        Livewire::actingAs($this->user)->test('pages::tools.import.index')->assertSet('accountId', (string) $this->account->id);
    });

    it('preselects the account used last', function () {
        $alior = ImportAccount::factory()->alior()->for($this->user)->create();
        $page = fn () => Livewire::actingAs($this->user)->test('pages::tools.import.index');

        $page()->assertSet('accountId', '');

        CardTransaction::factory()->for($this->user)->create(['ynab_account_id' => $alior->ynab_id]);
        $page()->assertSet('accountId', (string) $alior->id);
    });

    it('requires one of the user\'s own accounts', function () {
        fakeExtractor(screenshotRows());
        $foreign = ImportAccount::factory()->create();

        foreach (['', (string) $foreign->id] as $id) {
            Livewire::actingAs($this->user)
                ->test('pages::tools.import.index')
                ->set('accountId', $id)
                ->set('screenshots', [UploadedFile::fake()->image('a.png')])
                ->call('extract')
                ->assertHasErrors('accountId')
                ->assertSet('rows', []);
        }

        expect(app(TransactionExtractor::class)->calls)->toBe(0);
    });

    it('reads with the bank of the chosen account and saves into it', function () {
        fakeExtractor([
            new ExtractedTransaction(CarbonImmutable::parse('2026-11-15'), 'Kiosk', -5000, 'PLN', hasTime: false),
            new ExtractedTransaction(CarbonImmutable::parse('2026-11-15'), 'Kiosk', -5000, 'PLN', hasTime: false),
        ]);
        $alior = ImportAccount::factory()->alior()->for($this->user)->create(['ynab_id' => 'acc-alior', 'name' => 'Alior ROR']);

        Livewire::actingAs($this->user)
            ->test('pages::tools.import.index')
            ->set('accountId', (string) $alior->id)
            ->set('screenshots', [UploadedFile::fake()->image('a.png')])
            ->call('extract')
            ->assertCount('rows', 2)
            ->set('accountId', (string) $this->account->id) // switching during review must not move the rows
            ->call('save')
            ->assertSeeText('· Alior ROR')
            ->assertDontSee('00:00');

        expect(app(TransactionExtractor::class)->banks)->toBe(['alior'])
            ->and($this->user->cardTransactions()->pluck('ynab_account_id')->all())->toBe(['acc-alior', 'acc-alior']);
    });
});

describe('history of the selected account', function () {
    beforeEach(function () {
        $this->user->setYnabToken('token');
        $this->alior = ImportAccount::factory()->alior()->for($this->user)->create(['ynab_id' => 'acc-alior']);
        CardTransaction::factory()->for($this->user)->create(['description' => 'Revolut coffee']);
        CardTransaction::factory()->for($this->user)->create(['description' => 'Alior bakery', 'ynab_account_id' => 'acc-alior', 'source' => 'alior']);
    });

    it('follows the account selector and starts at page 1', function () {
        CardTransaction::factory()->count(30)->for($this->user)->create();

        Livewire::actingAs($this->user)
            ->test('pages::tools.import.index')
            ->set('accountId', (string) $this->account->id)
            ->assertDontSee('Alior bakery')
            ->call('gotoPage', 2)
            ->set('accountId', (string) $this->alior->id)
            ->assertSet('paginators.page', 1)
            ->assertSee('Alior bakery')
            ->assertDontSee('Revolut coffee')
            ->assertSee('Send 1 to YNAB');
    });

    it('lists all accounts when none is selected', function () {
        Livewire::actingAs($this->user)
            ->test('pages::tools.import.index')
            ->set('accountId', '')
            ->assertSee('Revolut coffee')
            ->assertSee('Alior bakery')
            ->assertSee('Send 2 to YNAB');
    });

    it('only sends the selected account', function () {
        fakeApis();

        Livewire::actingAs($this->user)
            ->test('pages::tools.import.index')
            ->set('accountId', (string) $this->alior->id)
            ->call('sendToYnab');

        expect($this->user->cardTransactions()->where('status', 'recorded')->pluck('description')->all())->toBe(['Alior bakery']);
        Http::assertSentCount(1);
    });
});

describe('account names', function () {
    beforeEach(function () {
        $this->user->setYnabToken('token');
        $this->account->update(['name' => 'Revolut']); // placeholder left by the first migration
        (require database_path('migrations/2026_12_30_000002_clear_placeholder_import_account_names.php'))->up();
    });

    it('replaces the placeholder with the YNAB name, once', function () {
        fakeApis(accounts: [['id' => 'acc-revolut', 'name' => "Karta  Suro\n"]]);

        foreach ([1, 2] as $visit) {
            Livewire::actingAs($this->user)
                ->test('pages::tools.import.index')
                ->assertSeeInOrder(['Karta Suro', 'Revolut'])
                ->assertDontSee('Revolut (Revolut)');
        }

        Http::assertSentCount(1);
    });

    it('shows the bank once when YNAB fails', function () {
        Http::fake(['*' => Http::response(['error' => ['detail' => 'down']], 503)]);

        Livewire::actingAs($this->user)
            ->test('pages::tools.import.index')
            ->assertOk()
            ->assertSee('Revolut')
            ->assertDontSee('Revolut (Revolut)');
    });
});
