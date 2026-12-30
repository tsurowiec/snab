<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Services\CardImport\Banks\Bank;
use App\Services\CardImport\Banks\Banks;
use Database\Factories\ImportAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A YNAB account that screenshots are imported into, and the bank (Bank::key()) whose prompt reads them.
 *
 * @property int $id
 * @property int $user_id
 * @property string $ynab_id
 * @property string $name YNAB account name, '' until known
 * @property string $type
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'ynab_id', 'name', 'type'])]
class ImportAccount extends Model
{
    use BelongsToUser;

    /** @use HasFactory<ImportAccountFactory> */
    use HasFactory;

    public function bank(): ?Bank
    {
        return Banks::get($this->type);
    }

    /** The YNAB account name, or the bank while the name isn't known yet. */
    public function displayName(): string
    {
        return $this->name !== '' ? $this->name : $this->bankLabel();
    }

    /** "Account name (Bank)", without repeating the bank when that is all the name says. */
    public function label(): string
    {
        $name = $this->displayName();
        $bank = $this->bankLabel();

        return $name === $bank ? $name : "{$name} ({$bank})";
    }

    private function bankLabel(): string
    {
        return $this->bank()?->label() ?? $this->type;
    }
}
