<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('finance_scopes', 'currency_code')) {
            Schema::table('finance_scopes', function (Blueprint $table): void {
                $table->char('currency_code', 3)->nullable();
            });
        }

        // Only a fresh install records its original currency. Old scopes require reconciliation.
        $scope = DB::table('finance_scopes')->where('type', 'organization')->where('code', 'default-organization')
            ->whereNull('currency_code')->first();
        $code = json_decode((string) $scope?->metadata, true)['currency_bootstrap'] ?? null;
        if ($scope && in_array($code, ['VND', 'USD'], true)) {
            DB::table('finance_scopes')->where('id', $scope->id)->whereNull('currency_code')
                ->update(['currency_code' => $code]);
        }
    }

    public function down(): void
    {
        // Restoring the pre-upgrade snapshot is required once scopes have a currency.
        if (DB::table('finance_scopes')->whereNotNull('currency_code')->exists()) {
            throw new RuntimeException('Refusing to discard scope currencies. Restore a verified snapshot instead.');
        }
        Schema::table('finance_scopes', fn (Blueprint $table) => $table->dropColumn('currency_code'));
    }
};
