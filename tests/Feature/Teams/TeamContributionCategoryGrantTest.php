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
use App\Models\TeamFinanceSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Teams\TeamContributionService;
use App\Services\Teams\TeamContributionSettingService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TeamContributionCategoryGrantTest extends TestCase
{
    use RefreshDatabase;

    public function test_reviewer_must_be_granted_the_configured_contribution_category(): void
    {
        $this->seed(PermissionSeeder::class);
        $tag = (string) Str::uuid();
        $actor = User::factory()->create(['status' => 'active', 'email' => 'actor-'.$tag.'@b06.test']);
        $reviewer = User::factory()->create(['status' => 'active', 'email' => 'reviewer-'.$tag.'@b06.test']);
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => $actor->id, 'created_by_user_id' => $actor->id,
            'name' => $tag, 'code' => 'reviewer-'.$tag, 'status' => 'active']);
        FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $reviewer->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $team->id, 'name' => $tag, 'slug' => $tag, 'guard_name' => 'web']);
        $role->givePermissionTo('teams.contributions.confirm');
        app(PermissionProvider::class)->assignRole($reviewer, $team, $role->id);
        $account = Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $actor->id,
            'name' => $tag, 'currency' => 'VND', 'opening_balance' => '0', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => $tag, 'type' => 'income', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id, 'name' => $tag,
            'depth' => 1, 'path' => '/'.$tag.'/', 'is_active' => true]);
        TeamFinanceSetting::create(['finance_scope_id' => $team->id, 'default_contribution_account_id' => $account->id,
            'default_contribution_sub_category_id' => $leaf->id, 'updated_by_user_id' => $actor->id]);
        $service = app(TeamContributionSettingService::class);
        $this->assertFalse($service->hasIndependentReviewer($team, $actor));
        RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
        $this->assertTrue($service->hasIndependentReviewer($team, $actor));
        SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id, 'parent_id' => $leaf->id,
            'name' => 'child-'.$tag, 'depth' => 2, 'path' => '/'.$leaf->id.'/child/', 'is_active' => true]);
        $this->assertFalse($service->readyForContribution($team));
    }

    public function test_reviewer_cannot_reject_contribution_from_an_ungranted_category(): void
    {
        $this->seed(PermissionSeeder::class);
        $tag = (string) Str::uuid();
        $actor = User::factory()->create(['status' => 'active', 'email' => 'review-'.$tag.'@b06.test']);
        $contributor = User::factory()->create(['status' => 'active', 'email' => 'contributor-'.$tag.'@b06.test']);
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => $actor->id, 'created_by_user_id' => $actor->id,
            'name' => $tag, 'code' => 'review-'.$tag, 'status' => 'active']);
        FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $actor->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $team->id, 'name' => $tag, 'slug' => $tag, 'guard_name' => 'web']);
        $role->givePermissionTo('teams.contributions.confirm');
        app(PermissionProvider::class)->assignRole($actor, $team, $role->id);
        $account = Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $actor->id,
            'name' => $tag, 'currency' => 'VND', 'opening_balance' => '0', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => $tag, 'type' => 'income', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id, 'name' => $tag,
            'depth' => 1, 'path' => '/'.$tag.'/', 'is_active' => true]);
        $transaction = Transaction::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $actor->id, 'account_id' => $account->id,
            'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id, 'type' => 'income', 'status' => 'pending_confirmation',
            'name' => $tag, 'amount' => '1000', 'transaction_date' => '2026-11-20']);
        $operation = FinanceOperation::create(['type' => 'team_contribution', 'status' => 'pending_confirmation',
            'initiated_by_user_id' => $contributor->id, 'occurred_at' => now()]);
        FinanceOperationTransaction::create(['finance_operation_id' => $operation->id, 'transaction_id' => $transaction->id, 'role' => 'team_inflow']);
        TeamContribution::create(['finance_operation_id' => $operation->id, 'finance_scope_id' => $team->id,
            'contributor_user_id' => $contributor->id, 'entry_mode' => 'member_personal', 'amount' => '1000', 'contributed_at' => '2026-11-20']);
        try {
            app(TeamContributionService::class)->reject($actor, $team, $operation, 'reason');
            $this->fail('Review must be blocked without category access');
        } catch (HttpException $error) {
            $this->assertSame(404, $error->getStatusCode());
        }
        $this->assertSame('pending_confirmation', $operation->fresh()->status->value);
    }

    public function test_record_requires_current_team_category_grant(): void
    {
        $this->seed(PermissionSeeder::class);
        $tag = (string) Str::uuid();
        $actor = User::factory()->create(['status' => 'active', 'email' => $tag.'@b06.test']);
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => $actor->id, 'created_by_user_id' => $actor->id,
            'name' => $tag, 'code' => 'contribution-'.$tag, 'status' => 'active']);
        FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $actor->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $team->id, 'name' => $tag, 'slug' => $tag, 'guard_name' => 'web']);
        $role->givePermissionTo(['teams.contributions.record', 'teams.contributions.settings.manage']);
        app(PermissionProvider::class)->assignRole($actor, $team, $role->id);
        $account = Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $actor->id,
            'name' => $tag, 'currency' => 'VND', 'opening_balance' => '0', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => $tag, 'type' => 'income', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id, 'name' => $tag,
            'depth' => 1, 'path' => '/'.$tag.'/', 'is_active' => true]);
        TeamFinanceSetting::create(['finance_scope_id' => $team->id, 'default_contribution_account_id' => $account->id,
            'default_contribution_sub_category_id' => $leaf->id, 'updated_by_user_id' => $actor->id]);
        try {
            app(TeamContributionSettingService::class)->update($team, $actor, $account->id, $leaf->id);
            $this->fail('Setting a destination without category access must be blocked');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('default_contribution_sub_category_id', $error->errors());
        }
        $key = (string) Str::uuid();
        $input = ['idempotency_key' => $key, 'contributor_user_id' => $actor->id, 'amount' => '1000', 'contributed_at' => '2026-11-20'];
        try {
            app(TeamContributionService::class)->recordByTeam($actor, $team, $input);
            $this->fail('Contribution must be blocked without a category grant');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('team_sub_category_id', $error->errors());
        }
        $this->assertDatabaseMissing('finance_intent_claims', ['public_key' => $key]);
        RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
        $operation = app(TeamContributionService::class)->recordByTeam($actor, $team, $input);
        $this->assertDatabaseHas('finance_intent_claims', ['finance_operation_id' => $operation->id, 'public_key' => $key]);
        $other = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id, 'name' => 'other-'.$tag,
            'depth' => 1, 'path' => '/other-'.$tag.'/', 'is_active' => true]);
        RoleCategoryPermission::query()->where('role_id', $role->id)->where('sub_category_id', $leaf->id)->update(['sub_category_id' => $other->id]);
        try {
            app(TeamContributionService::class)->recordByTeam($actor, $team, $input);
            $this->fail('Retry must not disclose the operation after grant revocation');
        } catch (HttpException $error) {
            $this->assertSame(404, $error->getStatusCode());
        }
        $this->assertSame(1, DB::table('finance_intent_claims')->where('public_key', $key)->count());
    }
}
