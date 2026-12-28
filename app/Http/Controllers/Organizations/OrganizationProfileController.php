<?php

namespace App\Http\Controllers\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Services\Organizations\OrganizationLifecycleService;
use App\Services\Organizations\OrganizationProfileService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class OrganizationProfileController extends Controller
{
    public function show(Request $request, FinanceScope $organization, OrganizationProfileService $profiles, OrganizationLifecycleService $lifecycle): Response
    {
        $profile = $profiles->profile($organization);
        $owner = (int) $organization->owner_user_id === (int) $request->user()->id;
        $canEdit = $organization->status === 'active' && ($owner || app(PermissionProvider::class)->canInScope($request->user(), $organization, 'organizations.profile.update'));
        return Inertia::render('Organizations/Profile', [
            'organization' => $organization->only(['id', 'code', 'name', 'status']),
            'profile' => $profile,
            'profileIncomplete' => trim((string) $profile['description']) === '',
            'version' => $lifecycle->version($organization), 'canEdit' => $canEdit,
        ]);
    }

    public function update(Request $request, FinanceScope $organization, OrganizationProfileService $profiles): RedirectResponse
    {
        $profiles->update($request->user(), $organization, $request->all());
        return back()->with('success', __('lang.organization_profile_saved'));
    }
}
