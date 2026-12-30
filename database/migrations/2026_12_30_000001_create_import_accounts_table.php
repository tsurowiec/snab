<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Card import and Alior payees become one import: each YNAB account is mapped to a bank type. */
return new class extends Migration
{
    /** Old setting key → bank type. Revolut first: it wins if both point to the same account. */
    private const SETTINGS = [
        'card_import_ynab_account_id' => 'revolut',
        'alior_ynab_account_id' => 'alior',
    ];

    public function up(): void
    {
        Schema::create('import_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('ynab_id');
            $table->string('name');
            $table->string('type', 32); // Bank::key()
            $table->timestamps();

            $table->unique(['user_id', 'ynab_id']);
        });

        Schema::table('card_transactions', function (Blueprint $table) {
            $table->string('ynab_account_id')->default(''); // '' = imported before an account was chosen
            $table->dropUnique(['user_id', 'hash']);
            $table->unique(['user_id', 'ynab_account_id', 'hash']);
        });

        foreach (self::SETTINGS as $key => $type) {
            foreach (DB::table('settings')->where('key', $key)->whereNotNull('value')->where('value', '!=', '')->get() as $setting) {
                DB::table('import_accounts')->insertOrIgnore([
                    'user_id' => $setting->user_id,
                    'ynab_id' => $setting->value,
                    'name' => ucfirst($type), // replaced by the YNAB name when the settings are saved
                    'type' => $type,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('card_transactions')
                    ->where('user_id', $setting->user_id)
                    ->where('source', $type)
                    ->update(['ynab_account_id' => $setting->value]);
            }
        }

        DB::table('settings')->whereIn('key', array_keys(self::SETTINGS))->delete();
    }

    public function down(): void
    {
        foreach (self::SETTINGS as $key => $type) {
            foreach (DB::table('import_accounts')->where('type', $type)->get() as $account) {
                DB::table('settings')->insertOrIgnore([
                    'user_id' => $account->user_id,
                    'key' => $key,
                    'value' => $account->ynab_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        Schema::table('card_transactions', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'ynab_account_id', 'hash']);
            $table->dropColumn('ynab_account_id');
            $table->unique(['user_id', 'hash']);
        });

        Schema::dropIfExists('import_accounts');
    }
};
