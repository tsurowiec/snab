<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The previous migration named carried-over accounts after their bank. Clear that, so the real name is fetched from YNAB. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['revolut' => 'Revolut', 'alior' => 'Alior'] as $type => $placeholder) {
            DB::table('import_accounts')->where('type', $type)->where('name', $placeholder)->update(['name' => '']);
        }
    }

    public function down(): void
    {
        // The placeholder names carried no information.
    }
};
