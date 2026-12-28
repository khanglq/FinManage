<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Services\Organizations\OrganizationLifecycleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class OrganizationSettingsController extends Controller
{
    public function index(Request $request, FinanceScope $organization, OrganizationLifecycleService $service): Response
    {
        $lifecycleEnabled = config('finmanage.organization_lifecycle_enabled', false);
        if (! $lifecycleEnabled) {
            app(\App\Services\Scopes\TimezoneChangePreview::class)->assertAuthorized($organization, $request->user());
        }
        $service->assertOwner($request->user(), $organization);
        abort_unless(in_array($organization->status, ['active', 'archived'], true), 404);
        return Inertia::render('Organizations/Settings', [
            'organization' => $organization->only(['id', 'code', 'name', 'status']),
            'version' => $service->version($organization),
            'lifecycleEnabled' => $lifecycleEnabled,
        ]);
    }

    public function update(Request $request, FinanceScope $organization, OrganizationLifecycleService $service): RedirectResponse
    {
        abort_unless(config('finmanage.organization_lifecycle_enabled', false), 404);
        $service->assertOwner($request->user(), $organization);
        $data = $request->validate(['name' => ['required', 'string', 'max:255'],
            'status' => ['required', Rule::in(['active', 'archived'])], 'version' => ['required', 'string', 'size:64']]);
        $service->update($request->user(), $organization, $data['name'], $data['status'], $data['version']);
        return back()->with('success', __('lang.organization_settings_updated'));
    }
}
