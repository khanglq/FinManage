<?php

namespace App\Http\Middleware;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\User;
use App\Services\ApplicationSettings;
use App\Services\Auth\PermissionScopeContext;
use App\Services\Auth\PermissionTeamContext;
use App\Services\Projects\ProjectAccessService;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\ScopeAccessService;
use App\Services\Scopes\WorkspaceEntryResolver;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        Inertia::encryptHistory();
        $settings = app(ApplicationSettings::class);
        $application = $settings->get();
        $language = $request->session()->get('language')
            ?? $request->cookie('language')
            ?? ($application['language'] ?? 'vi');
        $language = in_array($language, ['vi', 'en'], true) ? $language : 'vi';
        app()->setLocale($language);
        $user = $request->user();
        $activeProject = $request->route('project');
        $activeProject = $activeProject instanceof Project ? $activeProject : null;
        $activeTeam = $request->route('team');
        $activeTeam = $activeTeam instanceof FinanceScope
            && $activeTeam->type === FinanceScopeType::Team
            ? $activeTeam
            : null;
        $scopeAccess = app(ScopeAccessService::class);
        $accessibleOrganizations = $user
            ? $scopeAccess->accessibleScopes($user, FinanceScopeType::Organization->value)
            : collect();
        if ($user && $user->status === 'active' && config('finmanage.organization_lifecycle_enabled', false)) {
            $owned = FinanceScope::query()->where('type', FinanceScopeType::Organization->value)
                ->where('owner_user_id', $user->id)->whereIn('status', ['active', 'archived'])
                ->whereHas('members', fn ($query) => $query->where('user_id', $user->id)->where('status', 'active'))->get();
            $accessibleOrganizations = $accessibleOrganizations->merge($owned)->unique('id')->sortBy('name')->values();
        }
        $activeOrganization = $request->route('organization');
        if (is_numeric($activeOrganization)) {
            $activeOrganization = FinanceScope::query()->find((int) $activeOrganization);
        }
        $activeOrganization = $activeOrganization instanceof FinanceScope
            && $activeOrganization->type === FinanceScopeType::Organization
            ? $activeOrganization
            : null;
        if (! $activeOrganization && ($request->is('organization') || $request->is('organization/*')
            || $request->is('transactions') || $request->is('income') || $request->is('expense')
            || $request->is('upcoming-income') || $request->is('upcoming-expense'))) {
            $activeOrganization = $accessibleOrganizations->first(
                fn (FinanceScope $organization): bool => $organization->code === DefaultOrganizationScopeService::CODE,
            );
        }
        $globalAuthorization = $user ? $this->authorizationSnapshot($user) : $this->emptyAuthorization();
        $projectAuthorization = $user && $activeProject
            ? $this->authorizationSnapshot($user, $activeProject)
            : $this->emptyAuthorization();
        $teamAuthorization = $user && $activeTeam
            ? $this->authorizationSnapshotForScope($user, $activeTeam)
            : $this->emptyAuthorization();
        $organizationAuthorization = $user && $activeOrganization
            ? $this->authorizationSnapshotForScope($user, $activeOrganization)
            : $this->emptyAuthorization();
        $currentAuthorization = $activeTeam
            ? $teamAuthorization
            : ($activeProject ? $projectAuthorization : ($activeOrganization ? $organizationAuthorization : $globalAuthorization));
        $accessibleProjects = $user
            ? app(ProjectAccessService::class)->accessibleProjects($user)
            : collect();
        $accessibleTeams = $user
            ? $scopeAccess->accessibleScopes($user, FinanceScopeType::Team->value)
            : collect();
        $personalScope = $user
            ? app(PersonalFinanceScopeService::class)->getOrCreateForUser($user)
            : null;
        $activeScope = $this->activeScopeContext(
            $request,
            $personalScope,
            $activeOrganization,
            $activeProject,
            $activeTeam,
            $currentAuthorization,
        );
        $businessScope = match ($activeScope['kind']) {
            'personal' => $personalScope,
            'organization' => $activeOrganization,
            'project' => $activeProject?->financeScope,
            'team' => $activeTeam,
            default => null,
        };
        $currencySettings = $request->routeIs('personal.finance.settings', 'organizations.settings.index',
            'teams.settings.index', 'projects.settings.index');
        $currencyOptions = $currencySettings || $request->routeIs('organizations.create', 'teams.index', 'projects.index')
            ? app(\App\Services\Finance\CurrencyCatalog::class)->options()
            : null;
        if ($businessScope) {
            $activeScope['businessTimezone'] = $businessScope->business_timezone;
            $activeScope['timezoneChangeAvailable'] = false;
            $activeScope['currencyChangeAvailable'] = false;
            $timezoneEnabled = config('finmanage.timezone_change_enabled', false);
            if (($timezoneEnabled || ($currencySettings && $currencyOptions)) && $user
                && (int) $businessScope->owner_user_id === (int) $user->id) {
                try {
                    app(\App\Services\Scopes\TimezoneChangePreview::class)->assertAuthorized($businessScope, $user);
                    $activeScope['timezoneChangeAvailable'] = $timezoneEnabled;
                    $activeScope['currencyChangeAvailable'] = $currencySettings && $currencyOptions !== null
                        && ($activeScope['writable'] ?? true);
                } catch (\Illuminate\Auth\Access\AuthorizationException) {
                    // The server rechecks authorization on preview and confirmation.
                }
            }
            $activeScope['currency'] = $businessScope->currency_code;
            if ($currencySettings) {
                if ($activeScope['currencyChangeAvailable']) {
                    $activeScope['currencyConversionRequired'] = ! app(\App\Services\Scopes\ScopeCurrencySettings::class)->isEmpty($businessScope);
                    $activeScope['currencyConversionAvailable'] = (bool) config('finmanage.currency_change_enabled', false);
                }
            }
            $activeScope['settingsVersion'] = (int) $businessScope->settings_version;
            try {
                $activeScope['businessToday'] = app(\App\Services\Scopes\BusinessClock::class)
                    ->today($businessScope->business_timezone);
            } catch (\InvalidArgumentException) {
                $activeScope['businessToday'] = null;
            }
        }
        $availableScopes = $this->availableScopesPayload(
            $personalScope,
            $activeScope,
            $accessibleOrganizations,
            $accessibleProjects,
            $accessibleTeams,
            $globalAuthorization,
            $user,
        );

        return [
            ...parent::share($request),
            'activeScope' => $activeScope,
            'scopeCurrencyOptions' => $currencyOptions,
            'organizationTransactionsEnabled' => $activeOrganization !== null,
            'availableScopes' => $availableScopes,
            'auth' => [
                'user' => $user?->only('id', 'name', 'email', 'phone', 'status'),
                'roles' => $currentAuthorization['roles'],
                'permissions' => $currentAuthorization['permissions'],
                'global_roles' => $globalAuthorization['roles'],
                'global_permissions' => $globalAuthorization['permissions'],
                'project_roles' => $projectAuthorization['roles'],
                'project_permissions' => $projectAuthorization['permissions'],
                'team_roles' => $teamAuthorization['roles'],
                'team_permissions' => $teamAuthorization['permissions'],
                'organization_roles' => $organizationAuthorization['roles'],
                'organization_permissions' => $organizationAuthorization['permissions'],
            ],
            'projects' => [
                'accessible' => $accessibleProjects
                    ->map(fn (Project $project): array => [
                        'id' => $project->id,
                        'name' => $project->name,
                        'code' => $project->code,
                        'status' => $project->status,
                        'color' => $project->color,
                    ])
                    ->values(),
                'active' => $activeProject ? [
                    'id' => $activeProject->id,
                    'name' => $activeProject->name,
                    'code' => $activeProject->code,
                    'status' => $activeProject->status,
                    'color' => $activeProject->color,
                ] : null,
                'can_open_index' => $user
                    ? app(ProjectAccessService::class)->canOpenIndex($user)
                    : false,
            ],
            'teams' => [
                'accessible' => $accessibleTeams
                    ->map(fn (FinanceScope $team): array => [
                        'id' => $team->id,
                        'name' => $team->name,
                        'code' => $team->code,
                        'status' => $team->status,
                    ])
                    ->values(),
                'active' => $activeTeam ? [
                    'id' => $activeTeam->id,
                    'name' => $activeTeam->name,
                    'code' => $activeTeam->code,
                    'status' => $activeTeam->status,
                ] : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'authHistoryInvalidate' => fn () => $request->session()->get('auth_history_invalidate', false),
            ],
            'app' => [
                'name' => $application['company'] ?? config('app.name', 'FinManage'),
                'logo' => $application['logo'] ?? null,
                'logo_url' => $settings->logoUrl($application['logo'] ?? null),
                'currency' => $application['currency'] ?? config('finmanage.currency', 'VND'),
                'amount_decimals' => (int) ($application['amount_decimals'] ?? config('finmanage.amount_decimals', 3)),
                'date_format' => $application['date_format'] ?? 'Y-m-d',
                'businessTimezone' => config('finmanage.business_timezone_default'),
                'language' => $language,
            ],
            'translations' => trans('lang'),
        ];
    }

    /**
     * @return array{roles: list<string>, permissions: list<string>}
     */
    private function authorizationSnapshot(User $user, ?Project $project = null): array
    {
        $snapshotUser = clone $user;
        $callback = function () use ($snapshotUser): array {
            $snapshotUser->unsetRelation('roles');
            $snapshotUser->unsetRelation('permissions');

            return [
                'roles' => $snapshotUser->getRoleNames()->sort()->values()->all(),
                'permissions' => $snapshotUser->getAllPermissions()->pluck('name')->sort()->values()->all(),
            ];
        };

        return $project
            ? app(PermissionTeamContext::class)->runForProject($project, $callback)
            : app(PermissionTeamContext::class)->runGlobal($callback);
    }

    /**
     * @return array{roles: list<string>, permissions: list<string>}
     */
    private function emptyAuthorization(): array
    {
        return ['roles' => [], 'permissions' => []];
    }

    /**
     * @return array{roles: list<string>, permissions: list<string>}
     */
    private function authorizationSnapshotForScope(User $user, FinanceScope $scope): array
    {
        $snapshotUser = clone $user;

        return app(PermissionScopeContext::class)->runForScope($scope, function () use ($snapshotUser): array {
            $snapshotUser->unsetRelation('roles');
            $snapshotUser->unsetRelation('permissions');

            return [
                'roles' => $snapshotUser->getRoleNames()->sort()->values()->all(),
                'permissions' => $snapshotUser->getAllPermissions()->pluck('name')->sort()->values()->all(),
            ];
        });
    }

    /**
     * @param  array{roles: list<string>, permissions: list<string>}  $authorization
     * @return array{
     *     kind: string,
     *     id: int|null,
     *     name: string,
     *     parent: array{kind: string|null, id: int|null, name: string|null}|null,
     *     roleLabel: string|null,
     *     capabilities: list<string>
     * }
     */
    private function activeScopeContext(
        Request $request,
        ?FinanceScope $personalScope,
        ?FinanceScope $activeOrganization,
        ?Project $activeProject,
        ?FinanceScope $activeTeam,
        array $authorization,
    ): array {
        if ($activeTeam) {
            return [
                'kind' => FinanceScopeType::Team->value,
                'id' => $activeTeam->id,
                'code' => $activeTeam->code,
                'name' => $activeTeam->name,
                'writable' => $activeTeam->status === 'active',
                'isOwner' => config('finmanage.team_lifecycle_enabled', false) && $request->user()?->status === 'active'
                    && (int) $activeTeam->owner_user_id === (int) $request->user()?->id
                    && $activeTeam->members()->where('user_id', $request->user()?->id)->where('status', 'active')->exists(),
                'parent' => null,
                'roleLabel' => $authorization['roles'][0] ?? null,
                'capabilities' => $authorization['permissions'],
            ];
        }

        if ($activeProject && $activeProject->financeScope) {
            $projectScope = $activeProject->financeScope->loadMissing('parent');

            return [
                'kind' => FinanceScopeType::Project->value,
                'id' => $projectScope->id,
                'code' => $activeProject->code,
                'name' => $activeProject->name,
                'writable' => $activeProject->status === 'active'
                    && $projectScope->status === 'active'
                    && $projectScope->parent?->type === FinanceScopeType::Organization
                    && $projectScope->parent->status === 'active',
                'parent' => $projectScope->parent ? [
                    'kind' => $this->scopeTypeValue($projectScope->parent),
                    'id' => $projectScope->parent->id,
                    'name' => $projectScope->parent->name,
                ] : null,
                'roleLabel' => $authorization['roles'][0] ?? null,
                'capabilities' => $authorization['permissions'],
            ];
        }

        if ($activeOrganization) {
            return [
                'kind' => FinanceScopeType::Organization->value,
                'id' => $activeOrganization->id,
                'code' => $activeOrganization->code,
                'name' => $activeOrganization->name,
                'writable' => $activeOrganization->status === 'active',
                'isOwner' => config('finmanage.organization_lifecycle_enabled', false) && $request->user()?->status === 'active'
                    && (int) $activeOrganization->owner_user_id === (int) $request->user()?->id
                    && $activeOrganization->members()->where('user_id', $request->user()?->id)->where('status', 'active')->exists(),
                'parent' => null,
                'roleLabel' => $authorization['roles'][0] ?? null,
                'capabilities' => $authorization['permissions'],
            ];
        }

        if ($this->isAdminRoute($request) && $this->hasAdminCapability($authorization['permissions'])) {
            return [
                'kind' => 'admin',
                'id' => null,
                'name' => __('lang.nav_admin'),
                'parent' => null,
                'roleLabel' => $authorization['roles'][0] ?? null,
                'capabilities' => $authorization['permissions'],
            ];
        }

        $routeScope = $request->attributes->get('financeScope');
        $isPersonalRoute = $request->is('personal/finance') || $request->is('personal/finance/*');
        if ($personalScope && ($isPersonalRoute || ($routeScope instanceof FinanceScope && $routeScope->is($personalScope)))) {
            return [
                'kind' => FinanceScopeType::Personal->value,
                'id' => $personalScope->id,
                'name' => __('lang.personal_finance'),
                'parent' => null,
                'roleLabel' => null,
                'capabilities' => [],
            ];
        }

        return [
            'kind' => 'none',
            'id' => null,
            'name' => '',
            'parent' => null,
            'roleLabel' => null,
            'capabilities' => [],
        ];
    }

    /**
     * @return array{
     *     active: array<string, mixed>,
     *     groups: array{
     *         personal: list<array<string, mixed>>,
     *         organizations: list<array<string, mixed>>,
     *         projects: list<array<string, mixed>>,
     *         teams: list<array<string, mixed>>,
     *         admin: list<array<string, mixed>>
     *     },
     *     createActions: array{organization: string|null, project: string|null, team: string|null}
     * }
     */
    private function availableScopesPayload(
        ?FinanceScope $personalScope,
        array $activeScope,
        $accessibleOrganizations,
        $accessibleProjects,
        $accessibleTeams,
        array $globalAuthorization,
        ?User $user,
    ): array {
        $entry = app(WorkspaceEntryResolver::class);
        if ($user) {
            $entry->prime($user);
        }
        if (method_exists($accessibleOrganizations, 'loadMissing')) {
            $accessibleOrganizations->loadMissing('parent');
        }

        if (method_exists($accessibleProjects, 'loadMissing')) {
            $accessibleProjects->loadMissing('financeScope.parent');
        }

        if (method_exists($accessibleTeams, 'loadMissing')) {
            $accessibleTeams->loadMissing('parent');
        }

        return [
            'active' => $activeScope,
            'groups' => [
                'personal' => $personalScope ? [[
                    'kind' => FinanceScopeType::Personal->value,
                    'id' => $personalScope->id,
                    'name' => __('lang.personal_finance'),
                    'description' => null,
                    'href' => '/personal/finance',
                    'parentName' => null,
                    'badge' => null,
                    'isActive' => $activeScope['kind'] === FinanceScopeType::Personal->value,
                    'isPinned' => true,
                    'lastOpenedAt' => null,
                ]] : [],
                'organizations' => $accessibleOrganizations
                    ->map(fn (FinanceScope $organization): array => [
                        'kind' => FinanceScopeType::Organization->value,
                        'id' => $organization->id,
                        'name' => $organization->name,
                        'description' => $organization->code,
                        'href' => $user ? $entry->organization($user, $organization) : null,
                        'parentName' => null,
                        'badge' => $organization->status,
                        'isActive' => $activeScope['kind'] === FinanceScopeType::Organization->value
                            && (int) $activeScope['id'] === (int) $organization->id,
                        'isPinned' => $organization->code === DefaultOrganizationScopeService::CODE,
                        'lastOpenedAt' => null,
                    ])
                    ->filter(fn (array $item): bool => $item['href'] !== null)
                    ->values()
                    ->all(),
                'projects' => $accessibleProjects
                    ->map(fn (Project $project): array => [
                        'kind' => FinanceScopeType::Project->value,
                        'id' => $project->id,
                        'name' => $project->name,
                        'description' => $project->code,
                        'href' => $user ? $entry->project($user, $project) : null,
                        'parentName' => $project->financeScope?->parent?->name,
                        'badge' => $project->status,
                        'isActive' => $activeScope['kind'] === FinanceScopeType::Project->value
                            && (int) $activeScope['id'] === (int) $project->finance_scope_id,
                        'isPinned' => false,
                        'lastOpenedAt' => null,
                    ])
                    ->filter(fn (array $item): bool => $item['href'] !== null)
                    ->values()
                    ->all(),
                'teams' => $accessibleTeams
                    ->map(fn (FinanceScope $team): array => [
                        'kind' => FinanceScopeType::Team->value,
                        'id' => $team->id,
                        'name' => $team->name,
                        'description' => $team->code,
                        'href' => $user ? $entry->team($user, $team) : null,
                        'parentName' => $team->parent?->name,
                        'badge' => $team->status,
                        'isActive' => $activeScope['kind'] === FinanceScopeType::Team->value
                            && (int) $activeScope['id'] === (int) $team->id,
                        'isPinned' => false,
                        'lastOpenedAt' => null,
                    ])
                    ->filter(fn (array $item): bool => $item['href'] !== null)
                    ->values()
                    ->all(),
                'admin' => $this->adminScopeItems($activeScope, $globalAuthorization),
            ],
            'createActions' => [
                'organization' => $user ? '/organizations/create' : null,
                'project' => $user && app(ProjectAccessService::class)->creatableOrganizations($user)->isNotEmpty()
                    ? '/projects?create=1'
                    : null,
                'team' => '/teams',
            ],
        ];
    }

    private function scopeTypeValue(FinanceScope $scope): string
    {
        return $scope->type instanceof FinanceScopeType
            ? $scope->type->value
            : (string) $scope->type;
    }

    private function isAdminRoute(Request $request): bool
    {
        if ($request->is('settings/profile')) {
            return false;
        }

        return $request->is('admin')
            || $request->is('admin/*')
            || $request->is('settings')
            || $request->is('settings/*');
    }

    /**
     * @param  list<string>  $permissions
     */
    private function hasAdminCapability(array $permissions): bool
    {
        return $this->adminEntryHref($permissions) !== null;
    }

    /** @param list<string> $permissions */
    private function adminEntryHref(array $permissions): ?string
    {
        foreach ([
            'settings.view' => '/admin',
            'settings.users.manage' => '/admin/users',
            'settings.roles.manage' => '/settings/roles',
        ] as $permission => $href) {
            if (in_array($permission, $permissions, true)) {
                return $href;
            }
        }

        return null;
    }

    /**
     * @param  array{roles: list<string>, permissions: list<string>}  $authorization
     * @return list<array<string, mixed>>
     */
    private function adminScopeItems(array $activeScope, array $authorization): array
    {
        $href = $this->adminEntryHref($authorization['permissions']);
        if ($href === null) {
            return [];
        }

        return [[
            'kind' => 'admin',
            'id' => null,
            'name' => __('lang.nav_admin'),
            'description' => __('lang.admin_console'),
            'href' => $href,
            'parentName' => null,
            'badge' => null,
            'isActive' => $activeScope['kind'] === 'admin',
            'isPinned' => true,
            'lastOpenedAt' => null,
        ]];
    }
}
