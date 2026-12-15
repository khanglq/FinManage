<?php

namespace App\Http\Controllers\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\StoreProjectRequest;
use App\Http\Requests\Projects\UpdateProjectRequest;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\User;
use App\Services\Projects\ProjectAccessService;
use App\Services\Projects\ProjectBootstrapService;
use App\Services\Scopes\WorkspaceEntryResolver;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    public function index(Request $request, ProjectAccessService $projectAccessService): Response
    {
        $entry = app(WorkspaceEntryResolver::class);
        $entry->prime($request->user());
        $search = trim($request->string('search')->toString());
        $status = in_array($request->string('status')->toString(), ['active', 'paused', 'completed', 'archived'], true)
            ? $request->string('status')->toString()
            : 'current';
        $projects = $projectAccessService
            ->accessibleProjects($request->user(), $status === 'archived')
            ->when($status === 'current', fn ($items) => $items->where('status', '!=', 'archived'))
            ->when($status !== 'current', fn ($items) => $items->where('status', $status))
            ->when($search !== '', fn ($items) => $items->filter(function (Project $project) use ($search): bool {
                $needle = mb_strtolower($search);

                return str_contains(mb_strtolower($project->name), $needle)
                    || str_contains(mb_strtolower((string) $project->code), $needle);
            }));
        $projects->loadMissing('financeScope.parent');

        return Inertia::render('Projects/Index', [
            'projects' => $projects
                ->map(fn (Project $project): array => [
                    'id' => $project->id,
                    'name' => $project->name,
                    'code' => $project->code,
                    'description' => $project->description,
                    'status' => $project->status,
                    'color' => $project->color,
                    'starts_at' => $project->starts_at?->toDateString(),
                    'ends_at' => $project->ends_at?->toDateString(),
                    'is_deleted' => $project->trashed(),
                    'entry_url' => $project->trashed() ? null : $entry->project($request->user(), $project),
                    'can_update' => $project->financeScope?->parent?->type === FinanceScopeType::Organization
                        && $project->financeScope->parent->status === 'active'
                        && FinanceScopeMember::query()->where('finance_scope_id', $project->finance_scope_id)
                            ->where('user_id', $request->user()->id)->where('status', 'active')->exists()
                        && app(PermissionProvider::class)->canInScope($request->user(), $project->financeScope, 'projects.update'),
                    'can_delete' => $project->financeScope?->parent?->type === FinanceScopeType::Organization
                        && $project->financeScope->parent->status === 'active'
                        && FinanceScopeMember::query()->where('finance_scope_id', $project->finance_scope_id)
                            ->where('user_id', $request->user()->id)->where('status', 'active')->exists()
                        && app(PermissionProvider::class)->canInScope($request->user(), $project->financeScope, 'projects.delete'),
                ])
                ->values(),
            'filters' => [
                'search' => $search,
                'status' => $status,
            ],
            'organizations' => $projectAccessService->creatableOrganizations($request->user())
                ->map(fn (FinanceScope $organization): array => ['id' => $organization->id, 'name' => $organization->name, 'code' => $organization->code])->values(),
        ]);
    }

    public function store(StoreProjectRequest $request, ProjectBootstrapService $projectBootstrapService, PermissionProvider $permissions): RedirectResponse
    {
        $data = $request->validated();
        $organization = FinanceScope::query()->whereKey($data['organization_id'])->where('type', 'organization')->firstOrFail();
        $member = FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
            ->where('user_id', $request->user()->id)->where('status', 'active')->exists();
        abort_unless($request->user()->status === 'active' && $member && $permissions->canInScope($request->user(), $organization, 'projects.create'), 403);
        unset($data['organization_id']);
        try {
            DB::transaction(function () use ($request, $projectBootstrapService, $organization, $data, $permissions): void {
                $organization = FinanceScope::query()->whereKey($organization->id)->lockForUpdate()->firstOrFail();
                abort_unless($organization->type === FinanceScopeType::Organization && $organization->status === 'active', 404);
                $actor = User::query()->whereKey($request->user()->id)->where('status', 'active')->lockForUpdate()->first();
                $reader = app(ScopedPermissionReadLock::class);
                $member = $actor && FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
                    ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
                abort_unless($actor && $member && $permissions->canInScope($actor, $organization, 'projects.create')
                    && $reader->allows($actor, $organization, 'projects.create'), 403);
                $scope = FinanceScope::create([
                    'type' => FinanceScopeType::Project, 'parent_scope_id' => $organization->id,
                    'owner_user_id' => $request->user()->id, 'created_by_user_id' => $request->user()->id,
                    'name' => $data['name'], 'code' => $data['code'], 'status' => $data['status'],
                ]);
                $project = Project::create([
                    ...$this->projectData($data),
                    'finance_scope_id' => $scope->id,
                    'created_by_user_id' => $request->user()->id,
                ]);

                FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $request->user()->id, 'status' => 'active', 'joined_at' => now()]);
                $projectBootstrapService->bootstrapCreator($project, $request->user());
            });
        } catch (UniqueConstraintViolationException $exception) {
            $this->throwIfCodeConflict($data['code'], null, $exception);
        }

        return back()->with('success', __('lang.project_created'));
    }

    public function update(UpdateProjectRequest $request, Project $project): RedirectResponse
    {
        $data = $this->projectData($request->validated());
        try {
            DB::transaction(function () use ($request, $project, $data): void {
                [$project, $scope] = $this->lockProjectAccess($project, $request->user(), 'projects.update');
                $project->update($data);
                $scope->update(['name' => $data['name'], 'code' => $data['code'], 'status' => $data['status']]);
            });
        } catch (UniqueConstraintViolationException $exception) {
            $this->throwIfCodeConflict($data['code'], $project->id, $exception);
        }

        return back()->with('success', __('lang.project_updated'));
    }

    public function settings(Project $project): Response
    {
        $project->loadMissing('financeScope.parent');
        $parent = $project->financeScope?->parent;

        return Inertia::render('Projects/Settings', [
            'project' => ['name' => $project->name, 'code' => $project->code, 'status' => $project->status],
            'can_edit' => $parent?->type === FinanceScopeType::Organization && $parent->status === 'active',
            'version' => $this->settingsVersion($project),
        ]);
    }

    public function updateSettings(Request $request, Project $project): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'status' => ['required', \Illuminate\Validation\Rule::in(['active', 'paused', 'completed', 'archived'])],
            'version' => ['required', 'string', 'size:64'],
        ]);
        DB::transaction(function () use ($project, $request, $data): void {
            [$project, $scope] = $this->lockProjectAccess($project, $request->user(), 'projects.update');
            if (! hash_equals($this->settingsVersion($project), $data['version'])) {
                throw ValidationException::withMessages(['version' => __('lang.project_settings_stale')]);
            }
            $project->update(['name' => $data['name'], 'status' => $data['status'], 'is_active' => $data['status'] !== 'archived']);
            $scope->update(['name' => $data['name'], 'status' => $data['status']]);
        });

        return back()->with('success', __('lang.project_updated'));
    }

    public function settingsVersion(Project $project): string
    {
        return hash('sha256', json_encode($project->only(['id', 'name', 'code', 'status', 'description', 'color', 'starts_at', 'ends_at', 'updated_at']), JSON_THROW_ON_ERROR));
    }

    private function throwIfCodeConflict(string $code, ?int $ignoreId, UniqueConstraintViolationException $exception): never
    {
        $query = DB::table('projects')->whereRaw('LOWER(TRIM(code)) = ?', [Str::lower(trim($code))]);
        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => 'code'])]);
        }
        throw $exception;
    }

    public function destroy(Request $request, Project $project): RedirectResponse
    {
        $deleted = DB::transaction(function () use ($request, $project): bool {
            [$project, $scope] = $this->lockProjectAccess($project, $request->user(), 'projects.delete');
            if ($this->hasDependentFinanceData($project)) {
                return false;
            }
            $project->forceFill(['status' => 'archived', 'is_active' => false])->save();
            $scope->update(['status' => 'archived']);
            $project->delete();

            return true;
        });

        if (! $deleted) {
            return back()->with('error', __('lang.project_delete_blocked'));
        }

        return back()->with('success', __('lang.project_deleted'));
    }

    private function lockProjectAccess(Project $project, User $actor, string $permission): array
    {
        $project = Project::query()->lockForUpdate()->findOrFail($project->id);
        $scope = FinanceScope::query()->whereKey($project->finance_scope_id)
            ->where('type', FinanceScopeType::Project->value)->lockForUpdate()->firstOrFail();
        $parent = FinanceScope::query()->whereKey($scope->parent_scope_id)->sharedLock()->first();
        abort_unless($parent?->type === FinanceScopeType::Organization && $parent->status === 'active', 404);
        $member = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
            ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
        $user = User::query()->whereKey($actor->id)->where('status', 'active')->lockForUpdate()->exists();
        abort_unless($user && $member && app(ScopedPermissionReadLock::class)->allows($actor, $scope, $permission), 403);

        return [$project, $scope];
    }

    private function hasDependentFinanceData(Project $project): bool
    {
        return $project->categories()->exists()
            || $project->subCategories()->exists()
            || $project->accounts()->exists()
            || $project->transactions()->exists()
            || $project->budgets()->exists()
            || $project->goals()->exists();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function projectData(array $data): array
    {
        $data['is_active'] = ($data['status'] ?? 'active') !== 'archived';

        return $data;
    }
}
