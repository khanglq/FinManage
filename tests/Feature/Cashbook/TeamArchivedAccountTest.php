<?php

namespace Tests\Feature\Cashbook;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamArchivedAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_transactions_exclude_archived_categories_from_new_entries_and_preserve_history(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Team category archive']);
        $account = Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'Wallet', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id,
            'name' => 'Archived leaf', 'depth' => 1, 'path' => '/archive/', 'is_active' => true]);
        \App\Models\RoleCategoryPermission::create(['role_id' => app(TeamScopeService::class)->roleForKey($team, 'team-owner')->id, 'sub_category_id' => $leaf->id]);
        $transaction = Transaction::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Historical purchase', 'amount' => '100', 'transaction_date' => '2026-11-29']);
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Updated history', 'amount' => '100', 'transaction_date' => '2026-11-29'];
        $leaf->delete();
        $this->actingAs($owner)->get("/teams/{$team->code}/transactions")
            ->assertInertia(fn (Assert $page) => $page->has('sub_categories', 0)
                ->where('items.data.0.sub_category.name', 'Archived leaf'));
        $this->post("/teams/{$team->code}/transactions", $payload)->assertSessionHasErrors('sub_category_id');
        $this->put("/teams/{$team->code}/transactions/{$transaction->id}", [...$payload, 'split_version' => 0])->assertSessionHasNoErrors();
        $leaf->restore();
        $category->update(['is_active' => false]);
        $this->post("/teams/{$team->code}/transactions", $payload)->assertSessionHasErrors('sub_category_id');
        $this->get("/teams/{$team->code}/transactions")->assertInertia(fn (Assert $page) => $page->has('sub_categories', 0));
    }

    public function test_team_transactions_do_not_use_archived_accounts_for_new_entries(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Test team']);
        $account = Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'Archived account', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id,
            'name' => 'Food', 'depth' => 1, 'path' => '/test/', 'is_active' => true]);
        \App\Models\RoleCategoryPermission::create(['role_id' => app(TeamScopeService::class)->roleForKey($team, 'team-owner')->id, 'sub_category_id' => $leaf->id]);
        $transaction = Transaction::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Historical purchase', 'amount' => '100', 'transaction_date' => '2026-11-29']);
        $account->delete();
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Updated history', 'amount' => '100', 'transaction_date' => '2026-11-29'];

        $this->actingAs($owner)->get("/teams/{$team->code}/transactions")
            ->assertInertia(fn (Assert $page) => $page->has('accounts', 0)
                ->where('items.data.0.account.name', 'Archived account'));
        $this->post("/teams/{$team->code}/transactions", $payload)->assertSessionHasErrors('account_id');
        $this->put("/teams/{$team->code}/transactions/{$transaction->id}", [...$payload, 'split_version' => 0])->assertSessionHasNoErrors();
        $this->assertSame('Updated history', $transaction->fresh()->name);
        $inactive = Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'Inactive account', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => false]);
        $this->post("/teams/{$team->code}/transactions", [...$payload, 'account_id' => $inactive->id])
            ->assertSessionHasErrors('account_id');
        $this->assertSame(1, Transaction::where('finance_scope_id', $team->id)->count());
    }

    public function test_team_transaction_actions_reflect_create_update_and_delete_permissions_separately(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $service = app(TeamScopeService::class);
        $team = $service->createTeam($owner, ['name' => 'Team permissions']);
        $service->addAcceptedMember($team, $member);
        $service->roleForKey($team, 'team-member')->givePermissionTo(['transactions.create', 'accounts.create', 'categories.create']);

        $this->actingAs($member)->get("/teams/{$team->code}/transactions")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can_create', true)->where('can_update', false)->where('can_delete', false));
        $this->get("/teams/{$team->code}/accounts")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can_create', true)->where('can_update', false)->where('can_delete', false));
        $this->get("/teams/{$team->code}/categories")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can_create', true)->where('can_update', false)->where('can_delete', false));
    }
}
