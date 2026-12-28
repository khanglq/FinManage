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
use App\Services\Scopes\ScopeWriteFence;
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
    public function creationDateResolution(Request $request, PermissionProvider $permissions): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['organization_id' => ['required', 'integer'],
            'business_timezone' => ['nullable', 'string', 'timezone:all_with_bc'],
            'scope_settings_version' => ['required', 'integer', 'min:0'],
            'date' => ['required', 'date_format:Y-m-d'], 'time' => ['required', 'date_format:H:i:s']]);
        $organization = FinanceScope::query()->whereKey($data['organization_id'])->where('type', 'organization')->firstOrFail();
        $actor = $request->user();
        $member = FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
            ->where('user_id', $actor->id)->where('status', 'active')->exists();
        abort_unless($actor->status === 'active' && $member && $permissions->canInScope($actor, $organization, 'projects.create'), 403);
        return app(ScopeWriteFence::class)->run([(int) $organization->id], function () use ($data, $organization, $actor, $permissions) {
            $org = FinanceScope::query()->whereKey($organization->id)->lockForUpdate()->firstOrFail();
            abort_unless($org->type === FinanceScopeType::Organization && $org->status === 'active', 404);
            $user = User::query()->whereKey($actor->id)->where('status', 'active')->lockForUpdate()->first();
            $member = $user && FinanceScopeMember::query()->where('finance_scope_id', $org->id)
                ->where('user_id', $user->id)->where('status', 'active')->lockForUpdate()->exists();
            abort_unless($member && $permissions->canInScope($user, $org, 'projects.create')
                && app(ScopedPermissionReadLock::class)->allows($user, $org, 'projects.create'), 403);
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $org->id, $data['scope_settings_version']);
            $zone = app(\App\Services\Scopes\BusinessTimezone::class)->forNewProject($data['business_timezone'] ?? null, $org->business_timezone);
            return $this->projectDateCandidates($data, $zone);
        }, didWrite: static fn (): bool => false);
    }

    public function editDateResolution(Request $request, Project $project): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['scope_settings_version' => ['required', 'integer', 'min:0'],
            'date' => ['required', 'date_format:Y-m-d'], 'time' => ['required', 'date_format:H:i:s']]);
        return DB::transaction(function () use ($request, $project, $data) {
            [, $scope] = $this->lockProjectAccess($project, $request->user(), 'projects.update');
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $scope->id, $data['scope_settings_version']);
            return $this->projectDateCandidates($data, (string) $scope->business_timezone);
        });
    }

    private function projectDateCandidates(array $data, string $zone): \Illuminate\Http\JsonResponse
    {
        try {
            $midnights = \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, '00:00:00');
            if (count($midnights) > 1 && $data['time'] !== '00:00:00') {
                throw ValidationException::withMessages(['time' => __('lang.scope_date_choice_repeated_time')]);
            }
            return response()->json(['timezone' => $zone,
                'date_exists' => \App\Services\Scopes\LocalDateAnchor::dateHasInstants($data['date'], $zone),
                'midnight_candidates' => $midnights,
                'candidates' => \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, $data['time'])]);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['date' => __('lang.business_timezone_unknown')]);
        }
    }

    public function index(Request $request, ProjectAccessService $projectAccessService): Response
    {
        return DB::transaction(fn (): Response => $this->indexSnapshot($request, $projectAccessService));
    }

    private function indexSnapshot(Request $request, ProjectAccessService $projectAccessService): Response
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
            'timezone_options' => app(\App\Services\Scopes\BusinessTimezone::class)->options(),
            'default_timezone' => app(\App\Services\Scopes\BusinessTimezone::class)->forNewScope(),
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
                    'settings_version' => (int) $project->financeScope->settings_version,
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
                ->map(fn (FinanceScope $organization): array => ['id' => $organization->id, 'name' => $organization->name, 'code' => $organization->code, 'business_timezone' => $organization->business_timezone, 'settings_version' => (int) $organization->settings_version])->values(),
        ]);
    }

    public function store(StoreProjectRequest $request, ProjectBootstrapService $projectBootstrapService, PermissionProvider $permissions): RedirectResponse
    {
        $data = $request->validated();
        $key = $data['creation_request_id'] ?? null;
        unset($data['creation_request_id']);
        $requestPayload = $data;
        $expectedVersion = $data['scope_settings_version'] ?? null;
        $choices = $data['date_resolutions'] ?? [];
        unset($data['scope_settings_version'], $data['date_resolutions']);
        $organization = FinanceScope::query()->whereKey($data['organization_id'])->where('type', 'organization')->firstOrFail();
        $member = FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
            ->where('user_id', $request->user()->id)->where('status', 'active')->exists();
        abort_unless($request->user()->status === 'active' && $member && $permissions->canInScope($request->user(), $organization, 'projects.create'), 403);
        unset($data['organization_id']);
        try {
            app(\App\Services\Scopes\ScopeCreationRequest::class)->run(
                $request->user(), 'project', $key, $requestPayload,
                fn (): FinanceScope => app(ScopeWriteFence::class)->run([(int) $organization->id], function () use ($request, $projectBootstrapService, $organization, $data, $permissions, $expectedVersion, $choices): FinanceScope {
                $organization = FinanceScope::query()->whereKey($organization->id)->lockForUpdate()->firstOrFail();
                abort_unless($organization->type === FinanceScopeType::Organization && $organization->status === 'active', 404);
                $actor = User::query()->whereKey($request->user()->id)->where('status', 'active')->lockForUpdate()->first();
                $reader = app(ScopedPermissionReadLock::class);
                $member = $actor && FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
                    ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
                abort_unless($actor && $member && $permissions->canInScope($actor, $organization, 'projects.create')
                    && $reader->allows($actor, $organization, 'projects.create'), 403);
                app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $organization->id, $expectedVersion);
                if (DB::table('projects')->whereRaw('LOWER(TRIM(code)) = ?', [Str::lower(trim($data['code']))])->exists()) {
                    throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => __('lang.project_code')])]);
                }
                $scope = FinanceScope::create([
                    'type' => FinanceScopeType::Project, 'parent_scope_id' => $organization->id,
                    'owner_user_id' => $request->user()->id, 'created_by_user_id' => $request->user()->id,
                    'name' => $data['name'], 'code' => $data['code'], 'status' => $data['status'],
                    'currency_code' => app(\App\Services\Finance\CurrencyCatalog::class)->forNewScope($data['currency'] ?? null),
                    'business_timezone' => app(\App\Services\Scopes\BusinessTimezone::class)->forNewProject(
                        $data['business_timezone'] ?? null, $organization->business_timezone,
                    ),
                ]);
                unset($data['business_timezone'], $data['currency']);
                $project = new Project([
                    ...$this->projectData($data),
                    'finance_scope_id' => $scope->id,
                    'created_by_user_id' => $request->user()->id,
                ]);
                $project->chooseDateResolutions($choices)->save();

                FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $request->user()->id, 'status' => 'active', 'joined_at' => now()]);
                $projectBootstrapService->bootstrapCreator($project, $request->user());
                return $scope;
            }));
        } catch (UniqueConstraintViolationException $exception) {
            $this->throwIfCodeConflict($data['code'], null, $exception);
        }

        return back()->with('success', __('lang.project_created'));
    }

    public function update(UpdateProjectRequest $request, Project $project): RedirectResponse
    {
        $validated = $request->validated();
        $expectedVersion = $validated['scope_settings_version'] ?? null;
        $choices = $validated['date_resolutions'] ?? [];
        unset($validated['scope_settings_version'], $validated['date_resolutions']);
        $data = $this->projectData($validated);
        try {
            DB::transaction(function () use ($request, $project, $data, $expectedVersion, $choices): void {
                [$project, $scope] = $this->lockProjectAccess($project, $request->user(), 'projects.update');
                app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $scope->id, $expectedVersion);
                $project->fill($data)->chooseDateResolutions($choices)->save();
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
            throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => __('lang.project_code')])]);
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
        $scopeId = (int) $project->finance_scope_id;
        $parentId = (int) FinanceScope::query()->whereKey($scopeId)->value('parent_scope_id');
        abort_unless($parentId > 0, 404);
        return app(ScopeWriteFence::class)->run([$parentId, $scopeId], function () use ($project, $actor, $permission, $scopeId, $parentId): array {
            $scope = FinanceScope::query()->whereKey($scopeId)
                ->where('type', FinanceScopeType::Project->value)->lockForUpdate()->firstOrFail();
            abort_unless((int) $scope->parent_scope_id === $parentId, 409);
            $project = Project::query()->lockForUpdate()->findOrFail($project->id);
            abort_unless((int) $project->finance_scope_id === $scopeId, 409);
            $parent = FinanceScope::query()->whereKey($parentId)->sharedLock()->first();
            abort_unless($parent?->type === FinanceScopeType::Organization && $parent->status === 'active', 404);
            $member = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
            $user = User::query()->whereKey($actor->id)->where('status', 'active')->lockForUpdate()->exists();
            abort_unless($user && $member && app(ScopedPermissionReadLock::class)->allows($actor, $scope, $permission), 403);

            return [$project, $scope];
        });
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
