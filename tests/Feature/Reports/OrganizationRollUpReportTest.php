<?php

namespace Tests\Feature\Reports;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use App\Services\Reports\CategoryMappingService;
use App\Services\Reports\RollUpReportService;
use App\Services\Reports\TransactionCategoryOverrideService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrganizationRollUpReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_revoked_project_member_does_not_retain_project_rollup_access(): void
    {
        $fixture = $this->fixture();
        $this->transaction($fixture, 'Former member expense', '125', $fixture['freelancerSub']);
        FinanceScopeMember::query()->where('finance_scope_id', $fixture['project']->finance_scope_id)
            ->where('user_id', $fixture['user']->id)->update(['status' => 'inactive']);

        $report = app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user']);
        $this->assertSame(0, $report['totals']['transactions_count']);
        $this->assertSame([], $report['rows']);
    }

    public function test_rollup_mapping_uses_canonical_local_category(): void
    {
        $fixture = $this->fixture();
        app(CategoryMappingService::class)->createMapping(
            $fixture['freelancerSub'], $fixture['organization'], $fixture['humanResourceSub'], $fixture['user'],
        );
        $transaction = $this->transaction($fixture, 'Correct mapping', '125', $fixture['freelancerSub']);

        $report = app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user']);
        $row = collect($report['rows'])->firstWhere('sub_category', 'Human Resources');
        $this->assertNotNull($row);
        $this->assertSame('125.000', $row['expense_total']);
        $this->assertSame('mapping', $row['transactions'][0]['resolution']);
    }

    public function test_rollup_handles_project_transactions_without_direct_organization_transactions(): void
    {
        $fixture = $this->fixture();
        $transaction = $this->transaction($fixture, 'Project only', '125', $fixture['freelancerSub']);

        $report = app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user']);

        $this->assertSame('125.000', $report['totals_by_currency']['VND']['expense_total']);
        $this->assertSame(1, $report['totals']['transactions_count']);
        $this->assertSame($transaction->id, $report['rows'][0]['transactions'][0]['id']);
    }

    public function test_rollup_retains_archived_project_transactions_for_authorized_reporters(): void
    {
        $fixture = $this->fixture();
        $this->transaction($fixture, 'Archived project expense', '125', $fixture['freelancerSub']);
        $fixture['project']->update(['status' => 'archived']);
        $this->grantOrganizationRollup($fixture['owner'], $fixture['organization']);

        foreach ([$fixture['user'], $fixture['owner']] as $actor) {
            $report = app(RollUpReportService::class)->handle($fixture['organization'], $actor);
            $this->assertSame('125.000', $report['totals_by_currency']['VND']['expense_total']);
            $this->assertSame(1, $report['totals']['transactions_count']);
        }
    }

    public function test_rollup_separates_totals_and_category_rows_by_currency(): void
    {
        $fixture = $this->fixture();
        $fixture['account']->update(['currency' => 'VND']);
        $usdAccount = Account::create([
            'created_by_user_id' => $fixture['user']->id,
            'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'name' => 'USD project account', 'currency' => 'USD',
        ]);
        app(CategoryMappingService::class)->createMapping(
            $fixture['freelancerSub'], $fixture['organization'], $fixture['humanResourceSub'], $fixture['user'],
        );
        $this->transaction($fixture, 'VND expense', '100', $fixture['freelancerSub']);
        $this->transaction([...$fixture, 'account' => $usdAccount], 'USD expense', '5.25', $fixture['freelancerSub']);
        $upcoming = $this->transaction([...$fixture, 'account' => $usdAccount], 'Upcoming USD', '10', $fixture['freelancerSub']);
        $upcoming->update(['status' => 'upcoming']);

        $report = app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user']);
        $this->assertNull($report['totals']['expense_total']);
        $this->assertSame('100.000', $report['totals_by_currency']['VND']['expense_total']);
        $this->assertSame('5.250', $report['totals_by_currency']['USD']['expense_total']);
        $this->assertCount(2, $report['rows']);
        $this->assertSame(['USD', 'VND'], collect($report['rows'])->pluck('currency')->sort()->values()->all());
        $this->assertSame(2, $report['totals']['transactions_count']);
    }

    public function test_rollup_does_not_add_amounts_with_unknown_currency(): void
    {
        $fixture = $this->fixture();
        $first = $this->transaction($fixture, 'Unknown one', '100', $fixture['freelancerSub']);
        $second = $this->transaction($fixture, 'Unknown two', '5', $fixture['freelancerSub']);
        DB::table('transactions')->whereIn('id', [$first->id, $second->id])->update(['currency_snapshot' => null]);
        $report = app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user']);

        $this->assertNull($report['totals']['expense_total']);
        $this->assertSame([], $report['totals_by_currency']);
        $this->assertSame(2, $report['unknown_currency_count']);
        $this->assertCount(2, $report['rows']);
        $this->assertSame(['UNKNOWN', 'UNKNOWN'], collect($report['rows'])->pluck('currency')->all());
        $this->assertSame(['100.000', '5.000'], collect($report['rows'])->pluck('expense_total')->all());
    }

    public function test_rollup_resolves_override_mapping_and_unmapped_without_changing_project_category(): void
    {
        $fixture = $this->fixture();

        app(CategoryMappingService::class)->createMapping(
            $fixture['freelancerSub'],
            $fixture['organization'],
            $fixture['humanResourceSub'],
            $fixture['user'],
        );
        app(CategoryMappingService::class)->createMapping(
            $fixture['toolingSub'],
            $fixture['organization'],
            $fixture['humanResourceSub'],
            $fixture['user'],
        );

        $mapped = $this->transaction($fixture, 'Freelancer invoice', '100.000', $fixture['freelancerSub']);
        $overridden = $this->transaction($fixture, 'Tooling campaign', '200.000', $fixture['toolingSub']);
        $unmapped = $this->transaction($fixture, 'Unmapped license', '50.000', $fixture['unmappedSub'], type: 'income');

        app(TransactionCategoryOverrideService::class)->setOverride(
            $overridden,
            $fixture['organization'],
            $fixture['marketingSub'],
            $fixture['user'],
        );

        $report = app(RollUpReportService::class)->handle(
            $fixture['organization'],
            $fixture['user'],
            ['date_from' => '2026-07-01', 'date_to' => '2026-07-31'],
        );

        $this->assertSame('50.000', $report['totals']['income_total']);
        $this->assertSame('300.000', $report['totals']['expense_total']);
        $this->assertSame(3, $report['totals']['transactions_count']);

        $humanResource = collect($report['rows'])->firstWhere('sub_category', 'Human Resources');
        $marketing = collect($report['rows'])->firstWhere('sub_category', 'Marketing');
        $unmappedRow = collect($report['rows'])->firstWhere('is_unmapped', true);

        $this->assertSame('100.000', $humanResource['expense_total']);
        $this->assertSame('mapping', $humanResource['transactions'][0]['resolution']);
        $this->assertSame($mapped->id, $humanResource['transactions'][0]['id']);

        $this->assertSame('200.000', $marketing['expense_total']);
        $this->assertSame('override', $marketing['transactions'][0]['resolution']);
        $this->assertSame($overridden->id, $marketing['transactions'][0]['id']);

        $this->assertSame('50.000', $unmappedRow['income_total']);
        $this->assertSame('unmapped', $unmappedRow['transactions'][0]['resolution']);
        $this->assertSame($unmapped->id, $unmappedRow['transactions'][0]['id']);

        $this->assertSame($fixture['toolingSub']->id, $overridden->refresh()->sub_category_id);
        $this->assertSame($fixture['project']->finance_scope_id, $overridden->finance_scope_id);
    }

    public function test_rollup_filters_by_date_and_only_includes_reportable_child_projects(): void
    {
        $fixture = $this->fixture();
        $outsideProject = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $fixture['owner']->id,
            'name' => 'No Access Project',
            'code' => 'NOACCESS',
        ]);
        $outsideProject->financeScope()->update(['parent_scope_id' => $fixture['organization']->id]);
        $outsideSub = $this->subCategory('Outside Freelancer', $outsideProject);
        $outsideAccount = Account::create([
            'created_by_user_id' => $fixture['user']->id,
            'project_id' => $outsideProject->id,
            'finance_scope_id' => $outsideProject->finance_scope_id,
            'name' => 'Outside Wallet',
        ]);
        $this->transaction([
            ...$fixture,
            'project' => $outsideProject,
            'account' => $outsideAccount,
        ], 'Hidden expense', '900.000', $outsideSub);
        $this->transaction($fixture, 'June expense', '500.000', $fixture['freelancerSub'], date: '2026-06-30');
        $this->transaction($fixture, 'July expense', '125.000', $fixture['freelancerSub'], date: '2026-07-15');

        app(CategoryMappingService::class)->createMapping(
            $fixture['freelancerSub'],
            $fixture['organization'],
            $fixture['humanResourceSub'],
            $fixture['user'],
        );

        $report = app(RollUpReportService::class)->handle(
            $fixture['organization'],
            $fixture['user'],
            ['date_from' => '2026-07-01', 'date_to' => '2026-07-31'],
        );

        $this->assertSame('125.000', $report['totals']['expense_total']);
        $this->assertSame(1, $report['totals']['transactions_count']);
        $this->assertSame('July expense', $report['rows'][0]['transactions'][0]['name']);
    }

    public function test_rollup_keeps_unmapped_project_transaction_for_full_report_user(): void
    {
        $fixture = $this->fixture();
        $this->grantOrganizationRollup($fixture['user'], $fixture['organization']);

        $unmapped = $this->transaction(
            $fixture,
            'Unmapped project expense',
            '75.000',
            $fixture['unmappedSub'],
        );

        $report = app(RollUpReportService::class)->handle(
            $fixture['organization'],
            $fixture['user'],
            ['date_from' => '2026-07-01', 'date_to' => '2026-07-31'],
        );

        $unmappedRow = collect($report['rows'])->firstWhere('is_unmapped', true);

        $this->assertSame(1, $report['totals']['transactions_count']);
        $this->assertSame('75.000', $unmappedRow['expense_total']);
        $this->assertSame('unmapped', $unmappedRow['transactions'][0]['resolution']);
        $this->assertSame($unmapped->id, $unmappedRow['transactions'][0]['id']);
    }

    public function test_rollup_totals_keep_decimal_precision_for_large_amounts(): void
    {
        $fixture = $this->fixture();
        $fixture['account']->update(['currency' => 'USD']);

        app(CategoryMappingService::class)->createMapping(
            $fixture['freelancerSub'],
            $fixture['organization'],
            $fixture['humanResourceSub'],
            $fixture['user'],
        );
        for ($i = 1; $i <= 61; $i++) {
            $this->transaction($fixture, "Large invoice {$i}", '10000000000.01', $fixture['freelancerSub']);
        }

        $report = app(RollUpReportService::class)->handle(
            $fixture['organization'],
            $fixture['user'],
            ['date_from' => '2026-07-01', 'date_to' => '2026-07-31'],
        );

        $humanResource = collect($report['rows'])->firstWhere('sub_category', 'Human Resources');

        $this->assertSame('610000000000.610', $humanResource['expense_total']);
        $this->assertSame('610000000000.610', $report['totals']['expense_total']);
        $this->assertSame('-610000000000.610', $report['totals']['net_total']);
    }

    public function test_report_only_user_receives_aggregate_without_project_transaction_details(): void
    {
        $fixture = $this->fixture();
        $transaction = $this->transaction($fixture, 'Private project expense', '100.000', $fixture['freelancerSub']);
        $manager = User::factory()->create();
        $role = Role::create([
            'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'name' => 'report-only', 'guard_name' => 'web',
        ]);
        $role->givePermissionTo('reports.categories.view');
        $manager->roles()->attach($role->id, [
            'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
        ]);
        FinanceScopeMember::create(['finance_scope_id' => $fixture['project']->finance_scope_id, 'user_id' => $manager->id, 'status' => 'active']);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $fixture['freelancerSub']->id],
        ]);
        $report = app(RollUpReportService::class)->handle($fixture['organization'], $manager);
        $this->assertSame('100.000', $report['totals']['expense_total']);
        $this->assertSame([], $report['rows'][0]['transactions']);
        $this->assertStringNotContainsString('Private project expense', json_encode($report));
        $this->assertNotContains($transaction->id, collect($report['rows'])->flatMap(fn ($row) => array_column($row['transactions'], 'id'))->all());
    }

    public function test_rollup_includes_direct_organization_and_child_project_once(): void
    {
        $fixture = $this->fixture();
        $actor = User::factory()->create();
        $this->grantOrganizationRollup($actor, $fixture['organization']);
        $account = Account::create([
            'created_by_user_id' => $actor->id,
            'finance_scope_id' => $fixture['organization']->id,
            'name' => 'Organization wallet', 'currency' => 'VND', 'opening_balance' => '0',
        ]);
        Transaction::recordForCurrency('VND', [
            'created_by_user_id' => $actor->id, 'finance_scope_id' => $fixture['organization']->id,
            'project_id' => null, 'account_id' => $account->id, 'sub_category_id' => $fixture['humanResourceSub']->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Direct organization expense',
            'amount' => '100000', 'transaction_date' => '2026-07-10',
        ]);
        $this->transaction($fixture, 'Project expense', '300000', $fixture['freelancerSub']);
        $report = app(RollUpReportService::class)->handle($fixture['organization'], $actor, [
            'date_from' => '2026-07-01', 'date_to' => '2026-07-31',
        ]);
        $this->assertSame('400000.000', $report['totals_by_currency']['VND']['expense_total']);
        $this->assertSame(2, $report['totals']['transactions_count']);
        $this->assertSame('100000.000', collect($report['rows'])->firstWhere('sub_category', 'Human Resources')['expense_total']);
    }

    public function test_rollup_filters_currency_and_direction_before_totals(): void
    {
        $fixture = $this->fixture();
        $this->transaction($fixture, 'VND expense', '100', $fixture['freelancerSub']);
        $usd = Account::create(['created_by_user_id' => $fixture['user']->id, 'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id, 'name' => 'USD wallet', 'currency' => 'USD']);
        Transaction::recordForCurrency('USD', ['created_by_user_id' => $fixture['user']->id,
            'project_id' => $fixture['project']->id, 'finance_scope_id' => $fixture['project']->finance_scope_id,
            'account_id' => $usd->id, 'sub_category_id' => $fixture['freelancerSub']->id,
            'project_sub_category_id' => $fixture['freelancerSub']->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'USD expense', 'amount' => '5', 'transaction_date' => '2026-07-10']);
        $report = app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user'], [
            'date_from' => '2026-07-01', 'date_to' => '2026-07-31', 'type' => 'expense', 'currency' => 'USD',
        ]);
        $this->assertSame(['USD'], array_keys($report['totals_by_currency']));
        $this->assertSame('5.000', $report['totals_by_currency']['USD']['expense_total']);
        $this->assertSame(1, $report['totals']['transactions_count']);
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $user = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $owner->id,
            'name' => 'Project CRM',
            'code' => 'CRM',
        ]);
        $organization = $project->financeScope->parent;
        $freelancerSub = $this->subCategory('Freelancer', $project);
        $toolingSub = $this->subCategory('Tooling', $project);
        $unmappedSub = $this->subCategory('Local Misc', $project);
        $humanResourceSub = $this->subCategory('Human Resources', scope: $organization);
        $marketingSub = $this->subCategory('Marketing', scope: $organization);
        $role = Role::create([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-rollup-reporter',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo(['reports.categories.view', 'transactions.view']);
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        FinanceScopeMember::create([
            'finance_scope_id' => $project->finance_scope_id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $freelancerSub->id],
            ['type' => 'sub_category', 'id' => $toolingSub->id],
            ['type' => 'sub_category', 'id' => $unmappedSub->id],
        ]);
        $account = Account::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
            'currency' => 'VND',
        ]);

        return compact(
            'owner',
            'user',
            'project',
            'organization',
            'freelancerSub',
            'toolingSub',
            'unmappedSub',
            'humanResourceSub',
            'marketingSub',
            'account',
        );
    }

    private function grantOrganizationRollup(User $user, FinanceScope $organization): void
    {
        $name = 'rollup-org-'.$user->id;
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => $name, 'slug' => $name, 'guard_name' => 'web']);
        $role->givePermissionTo('reports.rollup.view');
        FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($user, $organization, $role->id);
    }

    private function subCategory(
        string $name,
        ?Project $project = null,
        mixed $scope = null,
    ): SubCategory {
        $category = Category::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $scope?->id ?? $project?->finance_scope_id,
            'name' => "{$name} Category",
            'type' => 'expense',
            'is_active' => true,
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $scope?->id ?? $project?->finance_scope_id,
            'category_id' => $category->id,
            'name' => $name,
            'depth' => 1,
            'path' => '/pending/',
            'is_active' => true,
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return $subCategory;
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function transaction(
        array $fixture,
        string $name,
        string $amount,
        SubCategory $subCategory,
        string $type = 'expense',
        string $date = '2026-07-10',
    ): Transaction {
        return Transaction::create([
            'created_by_user_id' => $fixture['user']->id,
            'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'account_id' => $fixture['account']->id,
            'sub_category_id' => $subCategory->id,
            'project_sub_category_id' => $subCategory->id,
            'type' => $type,
            'status' => 'settled',
            'name' => $name,
            'amount' => $amount,
            'transaction_date' => $date,
        ]);
    }
}
