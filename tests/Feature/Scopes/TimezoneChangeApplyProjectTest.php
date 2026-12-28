<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Goal;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\TimezoneChangeApplyProject;
use App\Services\Scopes\TimezoneChangePreviewRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TimezoneChangeApplyProjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_timezone_changes_both_project_and_finance_dates_without_moving_org(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id,
            'name' => 'Timezone project', 'code' => 'TIMEZONE-PROJECT', 'starts_at' => '2026-12-17', 'ends_at' => '2026-12-18']);
        $scope = $project->financeScope;
        $organization = $scope->parent;
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $owner->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'name' => 'timezone-project-owner', 'guard_name' => 'web']);
        $role->givePermissionTo(['projects.update', 'transactions.view', 'accounts.view', 'budgets.view', 'goals.view']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($owner, $scope, $role->id);
        $category = Category::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'name' => 'Project expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'category_id' => $category->id, 'name' => 'Project leaf']);
        RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
        $account = Account::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'created_by_user_id' => $owner->id, 'name' => 'Project account', 'currency' => 'VND']);
        $transaction = Transaction::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'created_by_user_id' => $owner->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Project transaction', 'amount' => '100', 'transaction_date' => '2026-12-17', 'due_date' => '2026-12-18']);
        $budget = Budget::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'created_by_user_id' => $owner->id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-12-01', 'amount' => '100']);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'created_by_user_id' => $owner->id,
            'name' => 'Project goal', 'target_amount' => '100', 'target_date' => '2026-12-17']);
        $anchors = DB::table('scope_time_anchors')->where('scope_id', $scope->id)->orderBy('id')->get()->toArray();
        $registry = app(TimezoneChangePreviewRegistry::class);
        $service = app(TimezoneChangeApplyProject::class);
        $preview = $registry->create($scope, $owner, 'America/Los_Angeles');
        $key = (string) Str::uuid();

        try {
            app(\App\Services\Scopes\TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $owner, (string) Str::uuid());
            $this->fail('A Project preview must not be accepted through the Personal entry point.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertTrue(true);
        }
        $result = $service->confirm($preview['preview_id'], $owner, $key);
        $this->assertSame('published', $result['status']);
        $this->assertSame('America/Los_Angeles', $scope->fresh()->business_timezone);
        $this->assertSame('Asia/Ho_Chi_Minh', $organization->fresh()->business_timezone);
        $this->assertSame('2026-12-16', $project->fresh()->starts_at->toDateString());
        $this->assertSame('2026-12-17', $project->fresh()->ends_at->toDateString());
        $this->assertSame('2026-12-16', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-11-30', $budget->fresh()->period_start->toDateString());
        $this->assertSame('2026-12-16', $goal->fresh()->target_date->toDateString());
        $this->assertEquals($anchors, DB::table('scope_time_anchors')->where('scope_id', $scope->id)->orderBy('id')->get()->toArray());
        $this->assertSame($result, $service->confirm($preview['preview_id'], $owner, $key));
        $back = $registry->create($scope->fresh(), $owner, 'Asia/Ho_Chi_Minh');
        $service->confirm($back['preview_id'], $owner, (string) Str::uuid());
        $this->assertSame('2026-12-17', $project->fresh()->starts_at->toDateString());
        $this->assertSame('2026-12-01', $budget->fresh()->period_start->toDateString());
        $this->assertEquals($anchors, DB::table('scope_time_anchors')->where('scope_id', $scope->id)->orderBy('id')->get()->toArray());
        $faultPreview = $registry->create($scope->fresh(), $owner, 'America/Los_Angeles');
        $faultKey = (string) Str::uuid();
        $injected = false;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$injected): void {
            if (! $injected && preg_match('/update [`"]?projects[`"]? set/i', $event->sql)) {
                $injected = true;
                throw new \RuntimeException('Injected project timezone fault');
            }
        });
        try {
            $service->confirm($faultPreview['preview_id'], $owner, $faultKey);
            $this->fail('A project date update failure must roll back all changes.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Injected project timezone fault', $exception->getMessage());
        }
        $this->assertTrue($injected);
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertSame('2026-12-17', $project->fresh()->starts_at->toDateString());
        $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-12-01', $budget->fresh()->period_start->toDateString());
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $faultKey]);
        $this->assertEquals($anchors, DB::table('scope_time_anchors')->where('scope_id', $scope->id)->orderBy('id')->get()->toArray());
        $role->revokePermissionTo('projects.update');
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $service->confirm($preview['preview_id'], $owner, $key);
    }
}
