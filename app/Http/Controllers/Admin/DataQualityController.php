<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Services\Organizations\OrganizationProfileService;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class DataQualityController extends Controller
{
    public function index(): Response
    {
        $scopesWithoutProject = DB::table('finance_scopes as scope')
            ->leftJoin('projects as project', function ($join): void {
                $join->on('project.finance_scope_id', '=', 'scope.id')->whereNull('project.deleted_at');
            })->where('scope.type', 'project')->where('scope.status', 'active')->whereNull('scope.deleted_at')
            ->whereNull('project.id');
        $projectsWithInvalidScope = DB::table('projects as project')
            ->leftJoin('finance_scopes as scope', 'scope.id', '=', 'project.finance_scope_id')
            ->leftJoin('finance_scopes as parent', 'parent.id', '=', 'scope.parent_scope_id')
            ->whereNull('project.deleted_at')->where('project.status', 'active')
            ->where(fn ($query) => $query->whereNull('scope.id')->orWhere('scope.type', '!=', 'project')
                ->orWhereNotNull('scope.deleted_at')->orWhereNull('parent.id')->orWhere('parent.type', '!=', 'organization')
                ->orWhereNotNull('parent.deleted_at'));
        $statusMismatches = DB::table('projects as project')->join('finance_scopes as scope', 'scope.id', '=', 'project.finance_scope_id')
            ->whereNull('project.deleted_at')->whereNull('scope.deleted_at')->where('scope.type', 'project')
            ->whereColumn('project.status', '!=', 'scope.status');
        $missingOrganizations = 0;
        $organizationExamples = [];
        $profileService = app(OrganizationProfileService::class);
        FinanceScope::query()->where('type', 'organization')->orderBy('id')
            ->chunkById(200, function ($scopes) use ($profileService, &$missingOrganizations, &$organizationExamples): void {
                foreach ($scopes as $scope) {
                    if (trim((string) $profileService->profile($scope)['description']) !== '') continue;
                    $missingOrganizations++;
                    if (count($organizationExamples) < 20) $organizationExamples[] = $scope->only(['id', 'name', 'code', 'status', 'owner_user_id']);
                }
            });

        return Inertia::render('Admin/DataQuality', [
            'checks' => [
                'active_scopes_without_project' => (clone $scopesWithoutProject)->count(),
                'active_projects_with_invalid_scope' => (clone $projectsWithInvalidScope)->count(),
                'project_status_mismatches' => (clone $statusMismatches)->count(),
                'organizations_missing_description' => $missingOrganizations,
            ],
            'examples' => [
                'scopes_without_project' => (clone $scopesWithoutProject)->select('scope.id', 'scope.name', 'scope.code', 'scope.owner_user_id')->orderBy('scope.id')->limit(20)->get(),
                'projects_with_invalid_scope' => (clone $projectsWithInvalidScope)->select('project.id as project_id', 'project.name', 'project.code', 'project.finance_scope_id')->orderBy('project.id')->limit(20)->get(),
                'status_mismatches' => (clone $statusMismatches)->select('project.id as project_id', 'project.name', 'project.code', 'project.status as project_status', 'scope.status as scope_status')->orderBy('project.id')->limit(20)->get(),
                'organizations_missing_description' => $organizationExamples,
            ],
        ]);
    }
}
