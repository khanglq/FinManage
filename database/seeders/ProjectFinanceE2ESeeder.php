<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Goal;
use App\Models\Project;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

class ProjectFinanceE2ESeeder extends Seeder
{
    public function run(): void
    {
        $this->call(PermissionSeeder::class);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->deleteE2EProjectsCreatedByTests();

        $admin = $this->user('Admin Demo', 'admin@example.test');
        $managerA = $this->user('Factory A Manager', 'project.manager@example.test');
        $viewerA = $this->user('Factory A Viewer', 'project.viewer@example.test');
        $noGlobalAccountUser = $this->user('Factory A Transaction Creator', 'project.no-global-account@example.test');
        $managerB = $this->user('Factory B Manager', 'project.b.manager@example.test');
        $outsider = $this->user('Project Outsider', 'outsider@example.test');
        $globalAccountant = $this->user('Global Accountant', 'global_accountant@example.test');

        $factoryA = $this->project($admin, 'Factory A', 'FACTORY-A');
        $factoryB = $this->project($admin, 'Factory B', 'FACTORY-B');

        $this->resetProjectFinanceData($factoryA, $factoryB);

        $common = $this->commonCategories();
        $projectA = $this->projectCategories($factoryA, 'Construction', ['Materials', 'Labor']);
        $projectB = $this->projectCategories($factoryB, 'Marketing', ['Ads']);
        $adminRole = Role::query()
            ->whereNull('project_id')
            ->where('name', 'admin')
            ->where('guard_name', 'web')
            ->first();

        if ($adminRole) {
            $this->appendRoleScopeToSubCategories($adminRole, array_values($common));
        }

        $mainWallet = $this->account($admin, null, 'Main Wallet', 'E2E-MAIN-WALLET', '10000000.000');
        $factoryACash = $this->account($managerA, $factoryA, 'Factory A Cash', 'E2E-FACTORY-A-CASH', '5000000.000');
        $factoryBCash = $this->account($managerB, $factoryB, 'Factory B Cash', 'E2E-FACTORY-B-CASH', '7000000.000');

        $managerGlobalRole = $this->globalRole('e2e-project-manager-global', [
            'dashboard.view',
            'reports.view',
            'reports.categories.view',
        ]);
        $this->scopeRoleToSubCategories($managerGlobalRole, array_values($common));

        $viewerGlobalRole = $this->globalRole('e2e-project-viewer-global', [
            'dashboard.view',
        ]);
        $outsiderRole = $this->globalRole('e2e-project-outsider-global', [
            'dashboard.view',
        ]);
        $accountantRole = $this->globalRole('e2e-global-accountant', [
            'dashboard.view',
            'accounts.view',
            'accounts.create',
            'accounts.update',
            'categories.view',
            'transactions.view',
            'transactions.create',
            'transactions.update',
            'transactions.delete',
            'transactions.pay',
            'transactions.import',
            'transactions.export',
            'reports.view',
            'reports.transactions.view',
            'reports.categories.view',
            'reports.export',
        ]);
        $this->scopeRoleToSubCategories($accountantRole, array_values($common));
        $organization = $factoryA->financeScope->parent;
        $organizationAccountantRole = Role::query()->updateOrCreate(
            ['finance_scope_id' => $organization->id, 'name' => 'e2e-org-accountant', 'guard_name' => 'web'],
            ['slug' => 'e2e-org-accountant-'.$organization->id, 'display_name' => 'E2E Organization Accountant', 'is_system' => false],
        );
        $organizationAccountantRole->syncPermissions($accountantRole->permissions()->pluck('name')->all());
        $this->scopeRoleToSubCategories($organizationAccountantRole, array_values($common));
        \App\Models\FinanceScopeMember::query()->updateOrCreate(
            ['finance_scope_id' => $organization->id, 'user_id' => $globalAccountant->id],
            ['status' => 'active', 'joined_at' => now(), 'removed_at' => null],
        );
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($globalAccountant, $organization, $organizationAccountantRole->id);

        // The Project manager's organization reports are granted explicitly in that scope.
        $organizationReporterRole = Role::query()->updateOrCreate(
            ['finance_scope_id' => $organization->id, 'name' => 'e2e-org-category-reporter', 'guard_name' => 'web'],
            ['slug' => 'e2e-org-category-reporter-'.$organization->id, 'display_name' => 'E2E Organization Category Reporter', 'is_system' => false],
        );
        $organizationReporterRole->syncPermissions(['reports.categories.view']);
        $this->scopeRoleToSubCategories($organizationReporterRole, array_values($common));
        \App\Models\FinanceScopeMember::query()->updateOrCreate(
            ['finance_scope_id' => $organization->id, 'user_id' => $managerA->id],
            ['status' => 'active', 'joined_at' => now(), 'removed_at' => null],
        );
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($managerA, $organization, $organizationReporterRole->id);

        $managerARole = $this->projectRole($factoryA, 'e2e-factory-a-manager', $this->projectManagerPermissions());
        $this->scopeRoleToSubCategories($managerARole, array_values($projectA));
        $viewerARole = $this->projectRole($factoryA, 'e2e-factory-a-viewer', [
            'dashboard.view',
            'transactions.view',
            'reports.categories.view',
        ]);
        $noGlobalAccountRole = $this->projectRole($factoryA, 'e2e-factory-a-transaction-creator', [
            'dashboard.view',
            'transactions.view',
            'transactions.create',
        ]);
        $managerBRole = $this->projectRole($factoryB, 'e2e-factory-b-manager', $this->projectManagerPermissions());
        $this->scopeRoleToSubCategories($managerBRole, array_values($projectB));

        $this->scopeRoleToSubCategories($viewerARole, [
            $projectA['materials'],
            $projectA['labor'],
        ]);
        $this->scopeRoleToSubCategories($noGlobalAccountRole, [
            $projectA['materials'],
        ]);

        foreach ([$admin, $managerA, $viewerA, $noGlobalAccountUser, $managerB, $outsider, $globalAccountant] as $projectUser) {
            $this->clearProjectRoles($projectUser, $factoryA);
            $this->clearProjectRoles($projectUser, $factoryB);
        }

        $this->attachGlobalRole($managerA, $managerGlobalRole);
        $this->attachGlobalRole($viewerA, $viewerGlobalRole);
        $this->attachGlobalRole($noGlobalAccountUser, $viewerGlobalRole);
        $this->attachGlobalRole($managerB, $managerGlobalRole);
        $this->attachGlobalRole($outsider, $outsiderRole);
        $this->attachGlobalRole($globalAccountant, $accountantRole);

        $this->attachProjectRole($admin, $factoryA, $managerARole);
        $this->attachProjectRole($admin, $factoryB, $managerBRole);
        $this->attachProjectRole($managerA, $factoryA, $managerARole);
        $this->attachProjectRole($viewerA, $factoryA, $viewerARole);
        $this->attachProjectRole($noGlobalAccountUser, $factoryA, $noGlobalAccountRole);
        $this->attachProjectRole($managerB, $factoryB, $managerBRole);

        $this->transaction($globalAccountant, null, $mainWallet, 'E2E-GLOBAL-OFFICE', [
            'name' => 'E2E Global office expense',
            'sub_category_id' => $common['office']->id,
            'amount' => '450.000',
        ]);
        $this->transaction($managerA, $factoryA, $factoryACash, 'E2E-FA-PROJECT-MATERIAL', [
            'name' => 'E2E Factory A project material',
            'sub_category_id' => $projectA['materials']->id,
            'amount' => '1200.000',
        ]);
        $this->transaction($managerA, $factoryA, $factoryACash, 'E2E-FA-COMMON-MATERIAL', [
            'name' => 'E2E Factory A material expense',
            'sub_category_id' => $projectA['materials']->id,
            'amount' => '800.000',
        ]);
        $this->transaction($managerA, $factoryA, $factoryACash, 'E2E-FA-DUAL-LABOR', [
            'name' => 'E2E Factory A contractor',
            'sub_category_id' => $projectA['labor']->id,
            'amount' => '1500.000',
        ]);
        $this->transaction($managerA, $factoryA, $factoryACash, 'E2E-FA-MAIN-WALLET', [
            'name' => 'E2E Factory A local wallet spend',
            'sub_category_id' => $projectA['materials']->id,
            'amount' => '275.000',
        ]);
        $this->transaction($managerA, $factoryA, $factoryACash, 'E2E-FA-UPCOMING', [
            'name' => 'E2E Factory A upcoming payment',
            'sub_category_id' => $projectA['materials']->id,
            'type' => 'upcoming_expense',
            'status' => 'upcoming',
            'amount' => '300.000',
            'due_date' => '2026-07-20',
        ]);
        $this->transaction($managerB, $factoryB, $factoryBCash, 'E2E-FB-DUAL-ADS', [
            'name' => 'E2E Factory B ad spend',
            'sub_category_id' => $projectB['ads']->id,
            'amount' => '700.000',
        ]);

        $this->writeFixtureFile(
            $factoryA,
            $factoryB,
            $mainWallet,
            $factoryACash,
            $factoryBCash,
            $common,
            $projectA,
            $projectB,
            $viewerARole,
        );

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function user(string $name, string $email): User
    {
        return User::updateOrCreate(
            ['email' => $email],
            ['name' => $name, 'status' => 'active', 'password' => 'password'],
        );
    }

    private function project(User $owner, string $name, string $code): Project
    {
        return DB::transaction(function () use ($owner, $name, $code): Project {
            /** @var Project $project */
            $project = $this->restorable(Project::class, ['code' => $code]);
            if (! $project->exists) {
                $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
                $scope = FinanceScope::create([
                    'type' => 'project', 'parent_scope_id' => $organization->id,
                    'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id,
                    'name' => $name, 'code' => $code, 'status' => 'active',
                    'currency_code' => $organization->currency_code,
                    'business_timezone' => $organization->business_timezone,
                ]);
                $project->finance_scope_id = $scope->id;
            } else {
                $scope = $project->financeScope()->lockForUpdate()->firstOrFail();
                if ($scope->type->value !== 'project' || ! $scope->parent || $scope->parent->type->value !== 'organization') {
                    throw new \LogicException('Existing E2E project has an invalid finance scope.');
                }
            }
            $project->fill([
                'created_by_user_id' => $owner->id,
                'name' => $name,
                'description' => "{$name} deterministic E2E project.",
                'status' => 'active',
                'color' => $code === 'FACTORY-A' ? '#2563eb' : '#16a34a',
                'starts_at' => '2026-07-01',
                'ends_at' => '2026-12-31',
                'is_active' => true,
            ])->save();
            $scope->update(['name' => $name, 'code' => $code, 'status' => 'active']);

            return $project->refresh();
        });
    }

    private function deleteE2EProjectsCreatedByTests(): void
    {
        Project::withTrashed()
            ->where('code', 'like', 'WAREHOUSE-%')
            ->get()
            ->each(function (Project $project): void {
                $roleIds = Role::query()
                    ->where('finance_scope_id', $project->finance_scope_id)
                    ->pluck('id');

                DB::table('model_has_roles')->where('finance_scope_id', $project->finance_scope_id)->delete();
                RoleCategoryPermission::query()->whereIn('role_id', $roleIds)->delete();
                DB::table('role_has_permissions')->whereIn('role_id', $roleIds)->delete();
                Role::query()->whereIn('id', $roleIds)->delete();

                $project->forceDelete();
            });
    }

    private function resetProjectFinanceData(Project ...$projects): void
    {
        $projectIds = collect($projects)->pluck('id')->all();

        $transactionIds = Transaction::withTrashed()
            ->where(function ($query) use ($projectIds): void {
                $query->whereIn('project_id', $projectIds)
                    ->orWhere('name', 'like', 'E2E%')
                    ->orWhere('reference', 'like', 'E2E%');
            })
            ->pluck('id');
        $projectSubCategoryIds = SubCategory::withTrashed()
            ->whereIn('project_id', $projectIds)
            ->pluck('id');

        if (Schema::hasTable('transaction_category_overrides')) {
            DB::table('transaction_category_overrides')
                ->whereIn('transaction_id', $transactionIds)
                ->delete();
        }

        if (Schema::hasTable('finance_category_mappings')) {
            DB::table('finance_category_mappings')
                ->whereIn('source_sub_category_id', $projectSubCategoryIds)
                ->delete();
        }

        Transaction::withTrashed()
            ->where(function ($query) use ($projectIds): void {
                $query->whereIn('project_id', $projectIds)
                    ->orWhere('name', 'like', 'E2E%')
                    ->orWhere('reference', 'like', 'E2E%');
            })
            ->get()
            ->each->forceDelete();

        Budget::withTrashed()
            ->whereIn('project_id', $projectIds)
            ->get()
            ->each->forceDelete();

        Goal::withTrashed()
            ->whereIn('project_id', $projectIds)
            ->get()
            ->each->forceDelete();

        Account::withTrashed()
            ->whereIn('project_id', $projectIds)
            ->get()
            ->each->forceDelete();

        RoleCategoryPermission::query()
            ->where(function ($query) use ($projectIds): void {
                $query->whereIn('category_id', Category::withTrashed()->whereIn('project_id', $projectIds)->select('id'))
                    ->orWhereIn('sub_category_id', SubCategory::withTrashed()->whereIn('project_id', $projectIds)->select('id'));
            })
            ->delete();

        SubCategory::withTrashed()
            ->whereIn('project_id', $projectIds)
            ->get()
            ->each->forceDelete();

        Category::withTrashed()
            ->whereIn('project_id', $projectIds)
            ->get()
            ->each->forceDelete();
    }

    /**
     * @return array<string, SubCategory>
     */
    private function commonCategories(): array
    {
        $income = $this->category(null, 'Income', 'income', '#16a34a');
        $expense = $this->category(null, 'Expense', 'expense', '#dc2626');

        return [
            'sales' => $this->subCategory(null, $income, 'Sales'),
            'materials' => $this->subCategory(null, $expense, 'Materials'),
            'labor' => $this->subCategory(null, $expense, 'Labor'),
            'office' => $this->subCategory(null, $expense, 'Office'),
        ];
    }

    /**
     * @param  list<string>  $subCategoryNames
     * @return array<string, SubCategory>
     */
    private function projectCategories(Project $project, string $categoryName, array $subCategoryNames): array
    {
        $category = $this->category($project, $categoryName, 'expense', '#f97316');

        return collect($subCategoryNames)
            ->mapWithKeys(fn (string $name): array => [
                strtolower($name) => $this->subCategory($project, $category, $name),
            ])
            ->all();
    }

    private function category(?Project $project, string $name, string $type, string $color): Category
    {
        /** @var Category $category */
        $category = $this->restorable(Category::class, [
            'project_id' => $project?->id,
            'name' => $name,
            'type' => $type,
        ]);
        $category->fill([
            'project_id' => $project?->id,
            'finance_scope_id' => $project?->finance_scope_id ?? app(DefaultOrganizationScopeService::class)->id(),
            'name' => $name,
            'type' => $type,
            'description' => 'E2E deterministic category.',
            'color' => $color,
            'icon' => null,
            'sort_order' => 10,
            'is_active' => true,
        ])->save();

        return $category->refresh();
    }

    private function subCategory(?Project $project, Category $category, string $name): SubCategory
    {
        /** @var SubCategory $subCategory */
        $subCategory = $this->restorable(SubCategory::class, [
            'project_id' => $project?->id,
            'category_id' => $category->id,
            'name' => $name,
        ]);
        $subCategory->fill([
            'project_id' => $project?->id,
            'finance_scope_id' => $category->finance_scope_id,
            'category_id' => $category->id,
            'parent_id' => null,
            'depth' => 1,
            'path' => $subCategory->exists ? "/{$subCategory->id}/" : '/pending/',
            'name' => $name,
            'description' => 'E2E deterministic sub-category.',
            'sort_order' => 10,
            'is_active' => true,
        ])->save();
        $subCategory->forceFill(['path' => "/{$subCategory->id}/"])->save();

        return $subCategory->refresh();
    }

    private function account(User $owner, ?Project $project, string $name, string $number, string $openingBalance): Account
    {
        /** @var Account $account */
        $account = $this->restorable(Account::class, ['account_number' => $number]);
        $account->fill([
            'created_by_user_id' => $owner->id,
            'project_id' => $project?->id,
            'finance_scope_id' => $project?->finance_scope_id ?? app(DefaultOrganizationScopeService::class)->id(),
            'name' => $name,
            'account_number' => $number,
            'opening_balance' => $openingBalance,
            'description' => 'E2E deterministic account.',
            'type' => 'cash',
            'currency' => 'VND',
            'is_active' => true,
        ])->save();

        return $account->refresh();
    }

    private function globalRole(string $name, array $permissions): Role
    {
        /** @var Role $role */
        $role = Role::query()->updateOrCreate(
            ['project_id' => null, 'name' => $name, 'guard_name' => 'web'],
            ['slug' => $name, 'display_name' => str($name)->headline()->toString(), 'is_system' => false],
        );
        $role->syncPermissions($permissions);

        return $role->refresh();
    }

    private function projectRole(Project $project, string $name, array $permissions): Role
    {
        /** @var Role $role */
        $role = Role::query()->updateOrCreate(
            ['finance_scope_id' => $project->finance_scope_id, 'name' => $name, 'guard_name' => 'web'],
            [
                'project_id' => $project->id,
                'slug' => $name,
                'display_name' => str($name)->headline()->toString(),
                'is_system' => false,
            ],
        );
        $role->syncPermissions($permissions);

        return $role->refresh();
    }

    /**
     * @param  list<SubCategory>  $subCategories
     */
    private function scopeRoleToSubCategories(Role $role, array $subCategories): void
    {
        RoleCategoryPermission::query()->where('role_id', $role->id)->delete();

        foreach ($subCategories as $subCategory) {
            RoleCategoryPermission::create([
                'role_id' => $role->id,
                'category_id' => null,
                'sub_category_id' => $subCategory->id,
            ]);
        }
    }

    /**
     * @param  list<SubCategory>  $subCategories
     */
    private function appendRoleScopeToSubCategories(Role $role, array $subCategories): void
    {
        foreach ($subCategories as $subCategory) {
            RoleCategoryPermission::query()->firstOrCreate([
                'role_id' => $role->id,
                'category_id' => null,
                'sub_category_id' => $subCategory->id,
            ]);
        }
    }

    private function attachGlobalRole(User $user, Role $role): void
    {
        DB::table('model_has_roles')->updateOrInsert([
            'role_id' => $role->id,
            'finance_scope_id' => 0,
            'model_type' => $user->getMorphClass(),
            'model_id' => $user->id,
        ], [
            'project_id' => 0,
        ]);
    }

    private function attachProjectRole(User $user, Project $project, Role $role): void
    {
        $this->clearProjectRoles($user, $project);
        DB::table('finance_scope_members')->updateOrInsert(
            ['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id],
            ['status' => 'active', 'joined_at' => now(), 'removed_at' => null, 'created_at' => now(), 'updated_at' => now()],
        );

        DB::table('model_has_roles')->insert([
            'role_id' => $role->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'model_type' => $user->getMorphClass(),
            'model_id' => $user->id,
        ]);
    }

    private function clearProjectRoles(User $user, Project $project): void
    {
        DB::table('model_has_roles')
            ->where('finance_scope_id', $project->finance_scope_id)
            ->where('model_type', $user->getMorphClass())
            ->where('model_id', $user->id)
            ->delete();
    }

    private function transaction(User $owner, ?Project $project, Account $account, string $reference, array $data): Transaction
    {
        /** @var Transaction $transaction */
        $transaction = $this->restorable(Transaction::class, ['reference' => $reference]);
        $transaction->fill([
            'created_by_user_id' => $owner->id,
            'project_id' => $project?->id,
            'finance_scope_id' => $account->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $data['sub_category_id'],
            'type' => $data['type'] ?? 'expense',
            'status' => $data['status'] ?? 'settled',
            'name' => $data['name'],
            'amount' => $data['amount'],
            'transaction_date' => $data['transaction_date'] ?? '2026-07-15',
            'due_date' => $data['due_date'] ?? null,
            'reference' => $reference,
            'description' => 'E2E deterministic transaction.',
            'receipt_path' => null,
            'receipt_original_name' => null,
            'receipt_mime' => null,
            'receipt_size' => null,
        ])->save();

        return $transaction->refresh();
    }

    /**
     * @param  array<string, SubCategory>  $common
     * @param  array<string, SubCategory>  $projectA
     * @param  array<string, SubCategory>  $projectB
     */
    private function writeFixtureFile(
        Project $factoryA,
        Project $factoryB,
        Account $mainWallet,
        Account $factoryACash,
        Account $factoryBCash,
        array $common,
        array $projectA,
        array $projectB,
        Role $viewerARole,
    ): void {
        $payload = [
            'projects' => [
                'factoryA' => ['id' => $factoryA->id, 'name' => $factoryA->name, 'code' => $factoryA->code],
                'factoryB' => ['id' => $factoryB->id, 'name' => $factoryB->name, 'code' => $factoryB->code],
            ],
            'accounts' => [
                'mainWallet' => ['id' => $mainWallet->id, 'name' => $mainWallet->name],
                'factoryACash' => ['id' => $factoryACash->id, 'name' => $factoryACash->name],
                'factoryBCash' => ['id' => $factoryBCash->id, 'name' => $factoryBCash->name],
            ],
            'categories' => [
                'commonMaterials' => ['id' => $common['materials']->id, 'name' => $common['materials']->name],
                'commonLabor' => ['id' => $common['labor']->id, 'name' => $common['labor']->name],
                'commonOffice' => ['id' => $common['office']->id, 'name' => $common['office']->name],
                'projectMaterials' => ['id' => $projectA['materials']->id, 'name' => $projectA['materials']->name],
                'projectLabor' => ['id' => $projectA['labor']->id, 'name' => $projectA['labor']->name],
                'projectBAds' => ['id' => $projectB['ads']->id, 'name' => $projectB['ads']->name],
                'projectBCategory' => ['id' => $projectB['ads']->category_id],
            ],
            'transactions' => [
                'upcoming' => ['id' => Transaction::where('reference', 'E2E-FA-UPCOMING')->value('id')],
                'factoryB' => ['id' => Transaction::where('reference', 'E2E-FB-DUAL-ADS')->value('id')],
            ],
            'roles' => [
                'viewerA' => ['id' => $viewerARole->id, 'name' => $viewerARole->name],
            ],
        ];

        file_put_contents(
            storage_path('app/project-finance-e2e-fixture.json'),
            json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $attributes
     */
    private function restorable(string $model, array $attributes): Model
    {
        /** @var Model $instance */
        $instance = $model::withTrashed()->firstOrNew($attributes);

        if (method_exists($instance, 'trashed') && $instance->trashed()) {
            $instance->restore();
        }

        return $instance;
    }

    private function projectManagerPermissions(): array
    {
        return [
            'dashboard.view',
            'accounts.view',
            'accounts.balance.view',
            'accounts.create',
            'accounts.update',
            'accounts.delete',
            'projects.update',
            'projects.delete',
            'projects.members.manage',
            'projects.roles.manage',
            'categories.view',
            'categories.create',
            'categories.update',
            'categories.delete',
            'transactions.view',
            'transactions.create',
            'transactions.update',
            'transactions.delete',
            'transactions.import',
            'transactions.export',
            'transactions.pay',
            'budgets.view',
            'budgets.create',
            'budgets.update',
            'budgets.delete',
            'goals.view',
            'goals.create',
            'goals.update',
            'goals.delete',
            'goals.deposit',
            'reports.view',
            'reports.categories.view',
            'reports.export',
        ];
    }
}
