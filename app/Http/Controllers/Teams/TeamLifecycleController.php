<?php

namespace App\Http\Controllers\Teams;

use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Services\Teams\TeamLifecycleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class TeamLifecycleController extends Controller
{
    public function update(Request $request, FinanceScope $team, TeamLifecycleService $lifecycle): RedirectResponse
    {
        abort_unless(config('finmanage.team_lifecycle_enabled', false), 404);
        $data = $request->validate([
            'status' => ['required', Rule::in(['active', 'archived'])],
            'version' => ['required', 'string', 'size:64'],
        ]);
        $lifecycle->change($request->user(), $team, $data['status'], $data['version']);

        return back()->with('success', __('lang.team_lifecycle_updated'));
    }
}
