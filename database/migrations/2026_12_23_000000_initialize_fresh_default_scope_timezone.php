<?php

use App\Services\Scopes\BusinessTimezone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $scope = DB::table('finance_scopes')->where('type', 'organization')
            ->where('code', 'default-organization')->whereNull('business_timezone')->first();
        if (! $scope) {
            return;
        }
        $metadata = json_decode((string) $scope->metadata, true);
        $source = is_array($metadata) ? ($metadata['timezone_bootstrap'] ?? null) : null;
        if (! is_string($source)) {
            return;
        }
        $zone = app(BusinessTimezone::class)->forNewScope($source);
        DB::table('finance_scopes')->where('id', $scope->id)->whereNull('business_timezone')
            ->update(['business_timezone' => $zone]);
    }

    public function down(): void
    {
        // Preserve timezone provenance; rollback must not discard user data.
    }
};
