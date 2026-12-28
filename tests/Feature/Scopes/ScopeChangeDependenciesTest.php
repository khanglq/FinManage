<?php

namespace Tests\Feature\Scopes;

use App\Models\FinanceScope;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\ScopeChangeDependencies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScopeChangeDependenciesTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_membership_is_a_dependency_even_before_the_first_split_exists(): void
    {
        $member = User::factory()->create();
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => User::factory()->create()->id,
            'name' => 'Future split team', 'code' => 'FUTURE-SPLIT-TEAM', 'status' => 'active',
            'business_timezone' => 'Asia/Ho_Chi_Minh']);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $member->id, 'status' => 'active']);

        $this->assertContains($team->id, app(ScopeChangeDependencies::class)->ids($personal));
    }

    public function test_project_and_organization_depend_on_each_other_but_not_other_organizations(): void
    {
        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id,
            'name' => 'Dependency project', 'code' => 'DEPENDENCY-PROJECT'])->refresh();
        $other = FinanceScope::create(['type' => 'organization', 'owner_user_id' => $owner->id,
            'name' => 'Independent organization', 'code' => 'INDEPENDENT-ORG', 'status' => 'active',
            'business_timezone' => 'Asia/Ho_Chi_Minh']);
        $scope = $project->financeScope;
        $organization = $scope->parent;
        $dependencies = app(ScopeChangeDependencies::class);

        $this->assertEqualsCanonicalizing([$scope->id, $organization->id], $dependencies->ids($scope));
        $this->assertContains($scope->id, $dependencies->ids($organization));
        $this->assertNotContains($other->id, $dependencies->ids($organization));
    }

    public function test_team_and_personal_with_obligations_are_dependencies_but_unrelated_personal_is_not(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $unrelated = User::factory()->create();
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $otherPersonal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($unrelated);
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id, 'name' => 'Dependency team',
            'code' => 'DEPENDENCY-TEAM', 'status' => 'active', 'business_timezone' => 'Asia/Ho_Chi_Minh']);
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-12-01',
            'period_end' => '2026-12-31', 'status' => 'closed']);
        TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $member->id, 'amount_due' => '100', 'amount_paid' => '0', 'status' => 'open']);
        $dependencies = app(ScopeChangeDependencies::class);

        $this->assertContains($personal->id, $dependencies->ids($team));
        $this->assertContains($team->id, $dependencies->ids($personal));
        $this->assertNotContains($otherPersonal->id, $dependencies->ids($team));
        $snapshot = $dependencies->snapshot($team);
        $this->assertSame((int) $personal->fresh()->data_revision, $snapshot[(string) $personal->id]['data_revision']);
        $this->assertSame((int) $team->fresh()->settings_version, $snapshot[(string) $team->id]['settings_version']);
    }

    public function test_linked_operation_legs_add_dependencies_even_without_membership_rows(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $personal->forceFill(['currency_code' => 'VND'])->save();
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id, 'name' => 'Linked team',
            'code' => 'LINKED-TEAM', 'status' => 'active', 'business_timezone' => 'Asia/Ho_Chi_Minh', 'currency_code' => 'VND']);
        $personalTransaction = $this->transaction($personal, $member);
        $teamTransaction = $this->transaction($team, $owner);
        $operationId = \Illuminate\Support\Facades\DB::table('finance_operations')->insertGetId([
            'type' => 'team_contribution', 'status' => 'confirmed', 'initiated_by_user_id' => $member->id,
            'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_operation_transactions')->insert([
            ['finance_operation_id' => $operationId, 'transaction_id' => $personalTransaction->id, 'role' => 'personal_outflow'],
            ['finance_operation_id' => $operationId, 'transaction_id' => $teamTransaction->id, 'role' => 'team_inflow'],
        ]);

        $dependencies = app(ScopeChangeDependencies::class);
        $this->assertContains($team->id, $dependencies->ids($personal));
        $this->assertContains($personal->id, $dependencies->ids($team));
    }

    private function transaction(FinanceScope $scope, User $owner): \App\Models\Transaction
    {
        $account = \App\Models\Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Dependency account', 'currency' => 'VND']);
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Dependency category', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Dependency leaf']);

        return \App\Models\Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Dependency transaction', 'amount' => '100', 'transaction_date' => '2026-12-17']);
    }
}
