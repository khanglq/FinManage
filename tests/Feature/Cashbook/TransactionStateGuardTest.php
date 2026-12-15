<?php

namespace Tests\Feature\Cashbook;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionStateGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_ordinary_void_rejects_review_and_rejected_transactions_in_personal_team_and_global(): void
    {
        $this->seed(PermissionSeeder::class);
        $globalCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Void global category', 'type' => 'expense']);
        $globalLeaf = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $globalCategory->id, 'name' => 'Void global subcategory']);
        $admin = $this->authorizeAsAdmin(User::factory()->create());
        $this->grantOrganizationTransactions($admin, $globalLeaf);
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($admin);
        $team = app(TeamScopeService::class)->createTeam($admin, ['name' => 'Void guard team']);
        foreach ([
            [null, null, '/organizations/default-organization/transactions'],
            [$personal->id, null, '/personal/finance/transactions'],
            [$team->id, null, '/teams/'.$team->code.'/transactions'],
        ] as [$scopeId, $projectId, $url]) {
            $account = Account::create(['created_by_user_id' => $admin->id, 'finance_scope_id' => $scopeId ?? $globalLeaf->finance_scope_id, 'project_id' => $projectId, 'name' => 'Void wallet', 'opening_balance' => '0', 'currency' => 'VND']);
            if ($scopeId === null) {
                $leaf = $globalLeaf;
            } else {
                $category = Category::create(['finance_scope_id' => $scopeId, 'project_id' => $projectId, 'name' => 'Void category', 'type' => 'expense']);
                $leaf = SubCategory::create(['finance_scope_id' => $scopeId, 'project_id' => $projectId, 'category_id' => $category->id, 'name' => 'Void subcategory']);
                if ($scopeId === $team->id) {
                    \App\Models\RoleCategoryPermission::create(['role_id' => app(TeamScopeService::class)->roleForKey($team, 'team-owner')->id, 'sub_category_id' => $leaf->id]);
                }
            }
            foreach (['pending_confirmation', 'rejected'] as $status) {
                $transaction = Transaction::create(['created_by_user_id' => $admin->id, 'finance_scope_id' => $scopeId ?? $globalLeaf->finance_scope_id, 'project_id' => $projectId,
                    'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'project_sub_category_id' => $projectId ? $leaf->id : null,
                    'global_sub_category_id' => $projectId ? null : $leaf->id, 'type' => 'expense', 'status' => $status,
                    'name' => 'Protected '.$status, 'amount' => '100', 'transaction_date' => '2026-11-30']);
                $response = $this->actingAs($admin)->deleteJson($url.'/'.$transaction->id);
                $this->assertSame(422, $response->getStatusCode(), $url.' '.$status);
                $response->assertJsonValidationErrors('transaction');
                $this->assertNotSoftDeleted('transactions', ['id' => $transaction->id]);
            }
        }
    }

    public function test_personal_crud_cannot_settle_upcoming_or_review_pending_items(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Wallet', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Item', 'is_active' => true]);
        foreach ([['upcoming_expense', 'upcoming'], ['expense', 'pending_confirmation'], ['expense', 'rejected']] as [$type, $status]) {
            $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
                'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
                'type' => $type, 'status' => $status, 'name' => $status, 'amount' => '100', 'transaction_date' => '2026-11-30']);
            $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
                'name' => 'Changed', 'amount' => '100', 'transaction_date' => '2026-11-30'];
            $this->actingAs($user)->putJson('/personal/finance/transactions/'.$transaction->id, $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('transaction');
            $this->assertSame($status, $transaction->fresh()->status);
            $this->assertSame($type, $transaction->fresh()->type);
        }
    }

    public function test_team_and_global_crud_cannot_turn_upcoming_into_settled(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'State team']);
        $globalCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Global expense', 'type' => 'expense']);
        $globalLeaf = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $globalCategory->id, 'name' => 'Global item']);
        $admin = $this->authorizeAsAdmin(User::factory()->create());
        $this->grantOrganizationTransactions($admin, $globalLeaf);
        $teamCategory = Category::create(['finance_scope_id' => $team->id, 'name' => 'Team expense', 'type' => 'expense', 'is_active' => true]);
        $teamLeaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $teamCategory->id, 'name' => 'Team item', 'is_active' => true]);
        \App\Models\RoleCategoryPermission::create(['role_id' => app(TeamScopeService::class)->roleForKey($team, 'team-owner')->id, 'sub_category_id' => $teamLeaf->id]);
        foreach ([[$owner, $team->id, $teamLeaf, '/teams/'.$team->code.'/transactions'], [$admin, null, $globalLeaf, '/organizations/default-organization/transactions']] as [$user, $scopeId, $leaf, $url]) {
            $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scopeId ?? $globalLeaf->finance_scope_id,
                'name' => 'Wallet', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
            $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scopeId ?? $globalLeaf->finance_scope_id,
                'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
                'type' => 'upcoming_expense', 'status' => 'upcoming', 'name' => 'Upcoming', 'amount' => '100', 'transaction_date' => '2026-11-30']);
            $this->actingAs($user)->putJson($url.'/'.$transaction->id, ['account_id' => $account->id, 'sub_category_id' => $leaf->id,
                'type' => 'expense', 'name' => 'Changed', 'amount' => '100', 'transaction_date' => '2026-11-30', 'split_version' => 0])
                ->assertUnprocessable()->assertJsonValidationErrors('transaction');
            $this->assertSame('upcoming', $transaction->fresh()->status);
        }
    }

    private function grantOrganizationTransactions(User $user, SubCategory $leaf): void
    {
        $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $user->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $scope->id, 'name' => 'state-guard-org', 'guard_name' => 'web']);
        $role->givePermissionTo(['transactions.update', 'transactions.delete']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $scope, $role->id);
        \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
    }
}
