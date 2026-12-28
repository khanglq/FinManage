<?php

namespace App\Services\Scopes;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class OrganizationScopeService
{
    public const OWNER_PERMISSIONS = [
        'organizations.members.manage', 'organizations.invitations.manage', 'organizations.roles.manage', 'organizations.profile.update',
        'projects.view', 'projects.create',
        'accounts.view', 'accounts.balance.view', 'accounts.create', 'accounts.update', 'accounts.delete',
        'categories.view', 'categories.create', 'categories.update', 'categories.delete',
        'transactions.view', 'transactions.create', 'transactions.update', 'transactions.delete',
        'transactions.pay', 'transactions.import', 'transactions.export',
        'budgets.view', 'budgets.create', 'budgets.update', 'budgets.delete',
        'goals.view', 'goals.create', 'goals.update', 'goals.delete', 'goals.deposit',
        'calendar.view', 'reports.view', 'reports.transactions.view', 'reports.monthly.view',
        'reports.income-vs-expense.view', 'reports.accounts.view', 'reports.categories.view',
        'reports.rollup.view', 'reports.export',
    ];

    public function __construct(private readonly PermissionProvider $permissions) {}

    public function create(User $owner, array $data): FinanceScope
    {
        return DB::transaction(function () use ($owner, $data): FinanceScope {
            $organization = FinanceScope::create([
                'type' => FinanceScopeType::Organization, 'parent_scope_id' => null,
                'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id,
                'name' => $data['name'], 'code' => $data['code'], 'status' => 'active',
                'currency_code' => app(\App\Services\Finance\CurrencyCatalog::class)->forNewScope($data['currency'] ?? null),
                'business_timezone' => app(BusinessTimezone::class)->forNewScope($data['business_timezone'] ?? null),
                'metadata' => array_key_exists('description', $data) ? ['profile' => [
                    'description' => trim($data['description']),
                    'address' => $data['address'] ?? null,
                    'email' => $data['email'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'website' => $data['website'] ?? null,
                    'tax_id' => $data['tax_id'] ?? null,
                ]] : null,
            ]);
            $role = Role::create([
                'finance_scope_id' => $organization->id, 'project_id' => null,
                'name' => 'organization-owner', 'guard_name' => 'web',
                'slug' => "organization-{$organization->id}-owner", 'display_name' => 'Organization Owner', 'is_system' => false,
            ]);
            $role->givePermissionTo(self::OWNER_PERMISSIONS);
            FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $owner->id, 'status' => 'active', 'joined_at' => now()]);
            $this->permissions->assignRole($owner, $organization, $role->id);

            return $organization;
        });
    }
}
