<?php

namespace App\Services\Reports;

use App\Models\FinanceScope;
use Illuminate\Support\Facades\DB;

final class ReportingScopeLock
{
    public function acquire(FinanceScope $scope): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::table('finance_scopes')->where('id', $scope->id)->update(['id' => DB::raw('id')]);
        }
        $locked = FinanceScope::query()->whereKey($scope->id)->lockForUpdate()->firstOrFail();
        abort_unless($locked->status === 'active', 404);
    }
}
