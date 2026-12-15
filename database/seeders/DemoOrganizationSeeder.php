<?php

namespace Database\Seeders;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\Scopes\OrganizationScopeService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DemoOrganizationSeeder extends Seeder
{
    private const MEMBER_PERMISSIONS = [
        'accounts.view', 'accounts.balance.view', 'categories.view',
        'transactions.view', 'transactions.create', 'transactions.update', 'transactions.delete', 'transactions.pay',
        'budgets.view', 'budgets.create', 'budgets.update', 'budgets.delete',
        'goals.view', 'goals.create', 'goals.update', 'goals.delete', 'goals.deposit',
        'calendar.view', 'reports.view', 'reports.transactions.view', 'reports.monthly.view',
        'reports.income-vs-expense.view', 'reports.accounts.view', 'reports.categories.view', 'reports.export',
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            $admin = User::where('email', 'admin@example.test')->firstOrFail();
            $member = User::where('email', 'user@example.test')->firstOrFail();
            $organization = FinanceScope::query()
                ->where('type', 'organization')
                ->where('code', DefaultOrganizationScopeService::CODE)
                ->lockForUpdate()
                ->firstOrFail();

            if ($organization->owner_user_id !== null && (int) $organization->owner_user_id !== (int) $admin->id) {
                throw new RuntimeException('The default organization already has another owner.');
            }
            if ($organization->owner_user_id === null) {
                $organization->update(['owner_user_id' => $admin->id]);
            }

            foreach ([
                ['user' => $admin, 'name' => 'organization-owner', 'slug' => "organization-{$organization->id}-owner", 'label' => 'Organization Owner', 'permissions' => OrganizationScopeService::OWNER_PERMISSIONS],
                ['user' => $member, 'name' => 'demo-finance-member', 'slug' => "organization-{$organization->id}-demo-finance-member", 'label' => 'Demo Finance Member', 'permissions' => self::MEMBER_PERMISSIONS],
            ] as $entry) {
                $memberships = FinanceScopeMember::where('finance_scope_id', $organization->id)
                    ->where('user_id', $entry['user']->id);
                if (! (clone $memberships)->where('status', 'active')->exists()) {
                    if ($memberships->exists()) {
                        continue;
                    }
                    FinanceScopeMember::create([
                        'finance_scope_id' => $organization->id,
                        'user_id' => $entry['user']->id,
                        'status' => 'active',
                        'joined_at' => now(),
                    ]);
                }

                $role = Role::firstOrCreate(
                    ['finance_scope_id' => $organization->id, 'name' => $entry['name'], 'guard_name' => 'web'],
                    ['slug' => $entry['slug'], 'display_name' => $entry['label'], 'is_system' => false],
                );
                if ($role->wasRecentlyCreated) {
                    $role->givePermissionTo($entry['permissions']);
                    $categories = Category::where('finance_scope_id', $organization->id)
                        ->whereIn('name', ['Salary', 'Freelance', 'Food', 'Transport', 'Education', 'Utilities'])
                        ->get();
                    foreach ($categories as $category) {
                        RoleCategoryPermission::firstOrCreate([
                            'role_id' => $role->id,
                            'category_id' => $category->id,
                            'sub_category_id' => null,
                        ]);
                    }
                }
                app(PermissionProvider::class)->assignRole($entry['user'], $organization, $role->id);
            }
        });
    }
}
