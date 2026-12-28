<?php

namespace App\Http\Controllers;

use App\Models\FinanceScope;
use App\Services\Finance\CurrencyCatalog;
use App\Services\Scopes\CurrencyChangePreviewRegistry;
use App\Services\Scopes\CurrencyChangePublisher;
use App\Services\Scopes\TimezoneChangePreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class ScopeCurrencyChangeController extends Controller
{
    public function show(Request $request, int $scopeId): Response
    {
        abort_unless(config('finmanage.currency_change_enabled', false), 404);
        $scope = FinanceScope::query()->findOrFail($scopeId);
        app(TimezoneChangePreview::class)->assertAuthorized($scope, $request->user());
        return Inertia::render('Scopes/Currency', [
            'scope' => $scope->only(['id', 'name', 'currency_code']),
            'currency_options' => app(CurrencyCatalog::class)->options(),
        ]);
    }

    public function preview(Request $request, int $scopeId, CurrencyChangePreviewRegistry $registry): JsonResponse
    {
        abort_unless(config('finmanage.currency_change_enabled', false), 404);
        $data = $request->validate(['currency' => ['required', 'string', 'size:3'], 'rate' => ['required', 'string', 'max:40']]);
        $scope = FinanceScope::query()->findOrFail($scopeId);
        return DB::transaction(function () use ($registry, $scope, $request, $data): JsonResponse {
            $result = $registry->create($scope, $request->user(), $data['currency'], $data['rate']);
            $public = collect($result)->only(['scope_id', 'from', 'to', 'rate', 'counts',
                'sample_accounts', 'exceptions', 'preview_id', 'expires_at'])->all();
            // Preview authority does not imply permission to inspect Team settlement details.
            $public['restricted_counts_hidden'] = $scope->type === \App\Enums\FinanceScopeType::Team;
            if ($public['restricted_counts_hidden']) {
                foreach (['team_contributions', 'team_transaction_splits', 'team_settlement_batches',
                    'team_member_settlements', 'team_settlement_payments', 'settlement_adjustments'] as $table) unset($public['counts'][$table]);
            }
            $canSeeDebts = $scope->type === \App\Enums\FinanceScopeType::Personal;
            if ($scope->type === \App\Enums\FinanceScopeType::Team) {
                $permissions = app(\App\Contracts\Auth\PermissionProvider::class);
                $locked = app(\App\Infrastructure\Auth\ScopedPermissionReadLock::class);
                $allow = fn (string $permission): bool => $permissions->canInScope($request->user(), $scope, $permission)
                    && $locked->allows($request->user(), $scope, $permission);
                $canSeeDebts = $allow('teams.settlements.view') && ($allow('teams.settlements.manage') || $allow('teams.settlements.confirm'));
            }
            // The inspector restricts Personal issues to its owner; Team identifiers are returned only to reviewers.
            $public['problem_settlement_ids'] = $canSeeDebts
                ? collect($result['obligation_issues'])->pluck('settlement_id')->filter(fn ($id): bool => $id !== null)
                    ->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all() : null;
            return response()->json($public);
        });
    }

    public function confirm(Request $request, int $scopeId, CurrencyChangePublisher $publisher): JsonResponse
    {
        abort_unless(config('finmanage.currency_change_enabled', false), 404);
        $data = $request->validate(['preview_id' => ['required', 'string', 'max:100'], 'run_key' => ['required', 'uuid']]);
        $matching = DB::table('migration_runs')->where('run_type', 'currency_preview')->where('run_key', $data['preview_id'])
            ->where('scope_id', $scopeId)->where('started_by_user_id', $request->user()->id)->exists();
        abort_unless($matching, 403);
        return response()->json($publisher->confirm($data['preview_id'], $request->user(), $data['run_key']));
    }
}
