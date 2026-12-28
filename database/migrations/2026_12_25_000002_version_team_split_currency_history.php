<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing evidence describes the original liability, including on a partial DDL retry.
        foreach (['team_transaction_splits', 'team_split_currency_bases'] as $name) {
            if (! Schema::hasColumn($name, 'currency_generation')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->unsignedInteger('currency_generation')->default(1);
                });
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restoring split generations requires a verified backup of both ledgers.');
    }
};
