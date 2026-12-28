<?php

namespace Tests\Feature\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceOperation;
use App\Models\FinanceOperationTransaction;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\TeamContribution;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TeamCategoryAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_transaction_index_does_not_expose_an_ungranted_category(): void
    {
        $this->seed(PermissionSeeder::class);
        $tag = (string) Str::uuid();
        $actor = User::factory()->create(['status' => 'active', 'email' => $tag.'@b06.test']);
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => $actor->id, 'created_by_user_id' => $actor->id,
            'name' => 'B06 '.$tag, 'code' => 'b06-'.$tag, 'status' => 'active', 'business_timezone' => 'Asia/Ho_Chi_Minh']);
        FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $actor->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $team->id, 'name' => 'b06-'.$tag, 'slug' => 'b06-'.$tag, 'guard_name' => 'web', 'is_system' => false]);
        $role->givePermissionTo(['teams.view', 'teams.members.manage', 'teams.contributions.view', 'accounts.view', 'accounts.update', 'transactions.view', 'transactions.create', 'categories.view', 'categories.create', 'categories.update', 'reports.view']);
        app(PermissionProvider::class)->assignRole($actor, $team, $role->id);
        $account = Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $actor->id, 'name' => $tag, 'currency' => 'VND', 'opening_balance' => '0', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => 'B06 '.$tag, 'type' => 'expense', 'is_active' => true]);
        $allowed = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id, 'name' => 'allowed '.$tag, 'depth' => 1, 'path' => '/allowed-'.$tag.'/', 'is_active' => true]);
        $secret = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id, 'name' => 'secret '.$tag, 'depth' => 1, 'path' => '/secret-'.$tag.'/', 'is_active' => true]);
        RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $allowed->id]);
        $secretTransaction = Transaction::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $actor->id, 'account_id' => $account->id,
            'sub_category_id' => $secret->id, 'global_sub_category_id' => $secret->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'secret-transaction-'.$tag, 'amount' => '1000', 'transaction_date' => '2026-11-20']);
        $operation = FinanceOperation::create(['type' => 'team_contribution', 'status' => 'confirmed', 'reference' => 'secret-contribution-'.$tag,
            'initiated_by_user_id' => $actor->id, 'occurred_at' => now()]);
        FinanceOperationTransaction::create(['finance_operation_id' => $operation->id, 'transaction_id' => $secretTransaction->id, 'role' => 'team_inflow']);
        TeamContribution::create(['finance_operation_id' => $operation->id, 'finance_scope_id' => $team->id, 'contributor_user_id' => $actor->id,
            'entry_mode' => 'team_recorded', 'amount' => '1000', 'contributed_at' => '2026-11-20']);

        $this->actingAs($actor)->get("/teams/{$team->code}/transactions")
            ->assertOk()->assertDontSee('secret-transaction-'.$tag)->assertDontSee('secret '.$tag);
        $this->get("/teams/{$team->code}/reports")
            ->assertOk()->assertDontSee('secret-transaction-'.$tag)->assertDontSee('secret '.$tag);
        $this->get("/teams/{$team->code}/categories")->assertOk()->assertDontSee('secret '.$tag);
        $this->get("/teams/{$team->code}/contributions")->assertOk()->assertDontSee('secret-contribution-'.$tag)->assertDontSee('secret '.$tag);
        $this->putJson("/teams/{$team->code}/sub-categories/{$secret->id}", [
            'category_id' => $category->id, 'name' => 'forbidden-change-'.$tag, 'is_active' => true,
        ])->assertNotFound();
        $this->assertSame('secret '.$tag, $secret->fresh()->name);
        $this->get("/teams/{$team->code}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('summary.transaction_total', 0)->where('summary.balance', null)->where('balance_by_currency', []));
        $this->get("/teams/{$team->code}/accounts")->assertOk()->assertInertia(fn ($page) => $page
            ->where('accounts.0.current_balance', null)->where('accounts.0.opening_balance', null)->where('accounts.0.transactions_count', 0));
        $this->putJson("/teams/{$team->code}/accounts/{$account->id}", ['name' => $tag, 'opening_balance' => '2000',
            'currency' => 'VND', 'is_active' => true])->assertForbidden();
        $this->assertSame('0.000', $account->fresh()->opening_balance);
        $viewer = User::factory()->create(['status' => 'active', 'email' => 'viewer-'.$tag.'@b06.test']);
        FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $viewer->id, 'status' => 'active']);
        $viewerRole = Role::create(['finance_scope_id' => $team->id, 'name' => 'viewer-'.$tag, 'slug' => 'viewer-'.$tag, 'guard_name' => 'web']);
        $viewerRole->givePermissionTo('teams.view');
        app(PermissionProvider::class)->assignRole($viewer, $team, $viewerRole->id);
        RoleCategoryPermission::create(['role_id' => $viewerRole->id, 'sub_category_id' => $allowed->id]);
        $this->actingAs($viewer)->get("/teams/{$team->code}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('summary.transaction_total', null)->where('summary.pending_contribution_total', null)
            ->where('summary.open_settlement_total', null)->where('summary.account_total', null)->where('balance_by_currency', []));
        $this->actingAs($actor);
        $this->postJson("/teams/{$team->code}/transactions", ['account_id' => $account->id, 'sub_category_id' => $secret->id,
            'type' => 'expense', 'name' => 'blocked-write-'.$tag, 'amount' => '1000', 'transaction_date' => '2026-11-20'])
            ->assertUnprocessable()->assertJsonValidationErrors('sub_category_id');
        $this->assertDatabaseMissing('transactions', ['name' => 'blocked-write-'.$tag]);
        $this->postJson("/teams/{$team->code}/transactions", ['account_id' => $account->id, 'sub_category_id' => $allowed->id,
            'type' => 'expense', 'name' => 'allowed-write-'.$tag, 'amount' => '1000', 'transaction_date' => '2026-11-20'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', ['name' => 'allowed-write-'.$tag, 'finance_scope_id' => $team->id]);
        $this->postJson("/teams/{$team->code}/transactions", ['account_id' => $account->id, 'sub_category_id' => $allowed->id,
            'type' => 'income', 'name' => 'wrong-type-'.$tag, 'amount' => '1000', 'transaction_date' => '2026-11-20'])
            ->assertUnprocessable()->assertJsonValidationErrors('sub_category_id');
        $this->assertDatabaseMissing('transactions', ['name' => 'wrong-type-'.$tag]);
        $inactiveParent = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id,
            'name' => 'inactive-'.$tag, 'depth' => 1, 'path' => '/pending/', 'is_active' => false]);
        $inactiveParent->update(['path' => '/'.$inactiveParent->id.'/']);
        $child = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id, 'parent_id' => $inactiveParent->id,
            'name' => 'child-'.$tag, 'depth' => 2, 'path' => '/pending/', 'is_active' => true]);
        $child->update(['path' => '/'.$inactiveParent->id.'/'.$child->id.'/']);
        RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $child->id]);
        $this->postJson("/teams/{$team->code}/transactions", ['account_id' => $account->id, 'sub_category_id' => $child->id,
            'type' => 'expense', 'name' => 'inactive-parent-'.$tag, 'amount' => '1000', 'transaction_date' => '2026-11-20'])
            ->assertUnprocessable()->assertJsonValidationErrors('sub_category_id');
        $this->assertDatabaseMissing('transactions', ['name' => 'inactive-parent-'.$tag]);
        $this->postJson("/teams/{$team->code}/categories", ['name' => 'new-'.$tag, 'type' => 'expense', 'is_active' => true])->assertRedirect();
        $createdCategory = Category::query()->where('finance_scope_id', $team->id)->where('name', 'new-'.$tag)->firstOrFail();
        $this->assertDatabaseHas('role_category_permissions', ['role_id' => $role->id, 'category_id' => $createdCategory->id]);
        $targetRole = Role::create(['finance_scope_id' => $team->id, 'name' => 'target-'.$tag, 'slug' => 'target-'.$tag, 'guard_name' => 'web', 'is_system' => false]);
        $this->get("/teams/{$team->code}/category-permissions")->assertOk();
        $this->patchJson("/teams/{$team->code}/category-permissions/{$targetRole->id}", [
            'category_scope' => [['type' => 'category', 'id' => $createdCategory->id]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('role_category_permissions', ['role_id' => $targetRole->id, 'category_id' => $createdCategory->id]);
        $archivedId = DB::table('categories')->insertGetId(['finance_scope_id' => $team->id, 'name' => 'archived-'.$tag,
            'type' => 'expense', 'is_active' => true, 'deleted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        RoleCategoryPermission::create(['role_id' => $targetRole->id, 'category_id' => $archivedId]);
        $this->get("/teams/{$team->code}/category-permissions")->assertOk()->assertInertia(fn ($page) => $page
            ->where('roles', fn ($roles) => collect($roles)->firstWhere('id', $targetRole->id)['can_edit'] === true));
        $this->patchJson("/teams/{$team->code}/category-permissions/{$targetRole->id}", [
            'category_scope' => [['type' => 'category', 'id' => $createdCategory->id]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('role_category_permissions', ['role_id' => $targetRole->id, 'category_id' => $archivedId]);
        $this->patchJson("/teams/{$team->code}/category-permissions/{$targetRole->id}", [
            'category_scope' => [['type' => 'sub_category', 'id' => $secret->id]],
        ])->assertUnprocessable();
        $this->assertDatabaseHas('role_category_permissions', ['role_id' => $targetRole->id, 'category_id' => $createdCategory->id]);
    }
}
