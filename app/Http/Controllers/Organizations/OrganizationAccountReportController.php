<?php

namespace App\Http\Controllers\Organizations;

use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class OrganizationAccountReportController extends Controller
{
    public function index(Request $request, FinanceScope $organization): Response
    {
        $this->authorizeMember($request, $organization);
        $filters = $this->filters($request);
        $base = '/organizations/'.rawurlencode($organization->code);
        return Inertia::render('Reports/Accounts', ['accounts' => $this->rows($request, $organization, $filters),
            'filters' => $filters, 'accountBasePath' => $base, 'reportBasePath' => $base.'/reports']);
    }

    public function export(Request $request, FinanceScope $organization): StreamedResponse
    {
        $this->authorizeMember($request, $organization);
        $filters = $this->filters($request);
        $accounts = $this->rows($request, $organization, $filters);
        $columns = ['name', 'account_number'];
        if ($accounts->contains(fn (array $row) => array_key_exists('opening_balance', $row))) array_push($columns, 'opening_balance', 'current_balance');
        array_push($columns, 'currency', 'visible_movement', 'date_from', 'date_to', 'status');
        $rows = $accounts->map(fn (array $account): array => array_map(fn (string $column) => [...$account, ...$filters][$column] ?? null, $columns));
        return response()->streamDownload(function () use ($columns, $rows): void {
            $output = fopen('php://output', 'wb');
            if ($output === false) return;
            fputcsv($output, $columns);
            foreach ($rows as $row) fputcsv($output, $row);
            fclose($output);
        }, 'finmanage-report-accounts.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function authorizeMember(Request $request, FinanceScope $scope): void
    {
        abort_unless($request->user()->status === 'active' && FinanceScopeMember::where('finance_scope_id', $scope->id)
            ->where('user_id', $request->user()->id)->where('status', 'active')->exists(), 403);
    }

    private function filters(Request $request): array
    {
        $data = $request->validate(['date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])]]);
        return ['date_from' => $data['date_from'] ?? null, 'date_to' => $data['date_to'] ?? null, 'status' => 'settled'];
    }

    private function rows(Request $request, FinanceScope $scope, array $filters): Collection
    {
        return DB::transaction(fn () => Account::query()->where('finance_scope_id', $scope->id)->whereNull('project_id')->orderBy('name')->get()
            ->map(fn (Account $account): array => ['id' => $account->id, 'name' => $account->name, 'account_number' => $account->account_number,
                'type' => $account->type, 'currency' => $account->currency,
                ...$account->reportAmountsFor($request->user(), $filters['date_from'], $filters['date_to'], FinanceContext::organization($scope))]));
    }
}
