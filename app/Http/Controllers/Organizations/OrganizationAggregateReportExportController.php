<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\ReportController;
use App\Models\FinanceScope;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrganizationAggregateReportExportController
{
    public function __invoke(Request $request, FinanceScope $organization, string $report, ReportController $controller): StreamedResponse
    {
        return $controller->export($request, $report);
    }
}
