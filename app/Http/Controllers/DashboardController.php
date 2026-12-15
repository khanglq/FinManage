<?php

namespace App\Http\Controllers;

use App\Queries\DashboardSummaryQuery;
use App\Enums\FinanceScopeType;
use App\Finance\FinanceContext;
use App\Models\FinanceScope;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardSummaryQuery $query): Response
    {
        $scope = $request->attributes->get('financeScope');
        abort_unless($scope instanceof FinanceScope && $scope->type === FinanceScopeType::Organization, 404);
        return Inertia::render('Dashboard/Index', $query->handle($request->user(), context: FinanceContext::organization($scope)));
    }
}
