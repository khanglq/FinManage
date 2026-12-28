<?php

namespace App\Http\Controllers;

use App\Models\FinanceScope;
use App\Services\Scopes\TimezoneChangeApply;
use App\Services\Scopes\TimezoneChangePreviewRegistry;
use App\Services\Scopes\TimezoneChangePreview;
use App\Services\Scopes\BusinessTimezone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Disabled until all scope writers and acceptance checks are ready. */
final class ScopeTimezoneChangeController extends Controller
{
    public function show(Request $request, int $scopeId, TimezoneChangePreview $preview, BusinessTimezone $timezones): Response
    {
        abort_unless(config('finmanage.timezone_change_enabled', false), 404);
        $scope = FinanceScope::query()->findOrFail($scopeId);
        $preview->assertAuthorized($scope, $request->user());

        return Inertia::render('Scopes/Timezone', [
            'scope' => $scope->only(['id', 'name', 'business_timezone']),
            'timezone_options' => $timezones->options(),
        ]);
    }

    public function preview(Request $request, int $scopeId, TimezoneChangePreviewRegistry $registry): JsonResponse
    {
        abort_unless(config('finmanage.timezone_change_enabled', false), 404);
        $data = $request->validate(['timezone' => ['required', 'string', 'max:64']]);
        $scope = FinanceScope::query()->findOrFail($scopeId);

        return response()->json($registry->create($scope, $request->user(), $data['timezone']));
    }

    public function confirm(Request $request, int $scopeId, TimezoneChangeApply $apply): JsonResponse
    {
        abort_unless(config('finmanage.timezone_change_enabled', false), 404);
        $data = $request->validate(['preview_id' => ['required', 'string', 'max:100'], 'run_key' => ['required', 'uuid']]);
        $scope = FinanceScope::query()->findOrFail($scopeId);
        $matching = DB::table('migration_runs')->where('run_type', 'timezone_preview')->where('run_key', $data['preview_id'])
            ->where('scope_id', $scopeId)->where('started_by_user_id', $request->user()->id)->exists();
        abort_unless($matching, 403);

        return response()->json($apply->confirm($data['preview_id'], $request->user(), $data['run_key'], $scope->type));
    }
}
