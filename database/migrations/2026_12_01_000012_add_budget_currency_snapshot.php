<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('budgets', 'currency_snapshot')) {
            Schema::table('budgets', fn (Blueprint $table) => $table->string('currency_snapshot', 3)->nullable());
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Removing budget currency data requires an explicitly approved migration.');
    }
};
