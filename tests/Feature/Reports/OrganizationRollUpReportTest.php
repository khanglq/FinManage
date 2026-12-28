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

    public function test_rollup_csv_localizes_unmapped_rows_for_each_language(): void
    {
        $fixture = $this->fixture();
        $this->grantOrganizationRollup($fixture['user'], $fixture['organization']);
        $role = Role::where('finance_scope_id', $fixture['organization']->id)->where('name', 'rollup-org-'.$fixture['user']->id)->firstOrFail();
        $role->givePermissionTo('reports.export');
        $this->transaction($fixture, 'No mapping', '50', $fixture['unmappedSub']);
        $url = '/organizations/'.$fixture['organization']->code.'/roll-up-report/export';

        $vi = $this->actingAs($fixture['user'])->withSession(['language' => 'vi'])->get($url)->assertOk()->streamedContent();
        $this->assertStringContainsString('Chưa ánh xạ', $vi);
        $this->assertStringNotContainsString('Unmapped', $vi);
        $en = $this->withSession(['language' => 'en'])->get($url)->assertOk()->streamedContent();
        $this->assertStringContainsString('Unmapped', $en);
        $this->assertStringNotContainsString('Chưa ánh xạ', $en);
    }

    public function test_empty_rollup_uses_organization_currency_and_never_guesses_it(): void
    {
        $fixture = $this->fixture();
        $organization = $fixture['organization'];
        $this->grantOrganizationRollup($fixture['user'], $organization);
        config(['finmanage.currency' => 'VND']);
        $organization->update(['currency_code' => 'USD']);

        $report = app(RollUpReportService::class)->handle($organization->fresh(), $fixture['user']);
        $this->assertSame(['USD'], array_keys($report['totals_by_currency']));
        $this->assertSame('0.000', $report['totals_by_currency']['USD']['expense_total']);

        $organization->update(['currency_code' => null]);
        $unknown = app(RollUpReportService::class)->handle($organization->fresh(), $fixture['user']);
        $this->assertSame([], $unknown['totals_by_currency']);
        $this->assertNull($unknown['totals']['expense_total']);

        $filtered = app(RollUpReportService::class)->handle($organization->fresh(), $fixture['user'], ['currency' => 'VND']);
        $this->assertSame(['VND'], array_keys($filtered['totals_by_currency']));
    }

    public function test_rollup_csv_requires_export_and_contains_the_filtered_aggregate(): void
    {
        $fixture = $this->fixture();
        $this->grantOrganizationRollup($fixture['user'], $fixture['organization']);
        $this->transaction($fixture, 'July', '100', $fixture['freelancerSub'], date: '2026-07-01');
        $this->transaction($fixture, 'August', '70', $fixture['freelancerSub'], date: '2026-08-01');
        $url = '/organizations/'.$fixture['organization']->code.'/roll-up-report/export?date_from=2026-07-01&date_to=2026-07-31';
        $this->actingAs($fixture['user'])->get($url)->assertForbidden();
        $role = Role::where('finance_scope_id', $fixture['organization']->id)->where('name', 'rollup-org-'.$fixture['user']->id)->firstOrFail();
        $role->givePermissionTo('reports.export');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $response = $this->actingAs($fixture['user']->fresh())->get($url)->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('100.000', $csv);
        $this->assertStringNotContainsString('70.000', $csv);
        $this->assertStringNotContainsString('July', $csv);
        $response = $this->get($url)->assertOk();
        $role->revokePermissionTo('reports.export');
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('Revoked export permission must prevent output.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertSame(403, $exception->getInnerException()->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    public function test_new_york_dst_report_filters_include_first_instant_and_exclude_next_day(): void
    {
        $fixture = $this->fixture();
        $fixture['organization']->update(['business_timezone' => 'America/New_York']);

        foreach ([
            '2026-03-08' => ['2026-03-08 04:59:59.999999', '2026-03-08 05:00:00.000000', '2026-03-09 03:59:59.999999', '2026-03-09 04:00:00.000000'],
            '2026-11-01' => ['2026-11-01 03:59:59.999999', '2026-11-01 04:00:00.000000', '2026-11-02 04:59:59.999999', '2026-11-02 05:00:00.000000'],
        ] as $day => $instants) {
            $ids = [];
            foreach ($instants as $index => $instant) {
                $entry = $this->transaction($fixture, "New York boundary {$day} {$index}", '100', $fixture['freelancerSub'], date: $day);
                DB::table('scope_time_anchors')->where('entity_type', 'transaction')->where('entity_id', $entry->id)
                    ->where('field_key', 'transaction_date')->update(['instant_utc' => $instant, 'source_kind' => 'exact']);
                $ids[] = $entry->id;
            }

            $report = app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user'],
                ['date_from' => $day, 'date_to' => $day]);
            $actualIds = collect($report['rows'])->flatMap(fn (array $row) => array_column($row['transactions'], 'id'))->all();
            $this->assertSame(2, $report['totals']['transactions_count']);
            $this->assertContains($ids[1], $actualIds);
            $this->assertContains($ids[2], $actualIds);
            $this->assertNotContains($ids[0], $actualIds);
            $this->assertNotContains($ids[3], $actualIds);
        }
    }

    public function test_rollup_includes_both_pieces_of_a_discontinuous_local_day(): void
    {
        $fixture = $this->fixture();
        $fixture['organization']->update(['business_timezone' => 'America/St_Johns']);
        $fixture['project']->financeScope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        foreach (['1988-10-30 01:30:00.000000', '1988-10-30 01:31:00.000000', '1988-10-30 03:30:00.000000'] as $index => $instant) {
            $transaction = $this->transaction($fixture, 'Repeated day '.$index, '100', $fixture['freelancerSub'], date: '1988-10-30');
            DB::table('scope_time_anchors')->where('entity_type', 'transaction')->where('entity_id', $transaction->id)
                ->where('field_key', 'transaction_date')->update(['instant_utc' => $instant, 'source_kind' => 'exact']);
        }
        $service = app(RollUpReportService::class);
        $report = $service->handle($fixture['organization'], $fixture['user'], ['date_from' => '1988-10-30', 'date_to' => '1988-10-30']);
        $this->assertSame(2, $report['totals']['transactions_count']);
        $previous = $service->handle($fixture['organization'], $fixture['user'], ['date_to' => '1988-10-29']);
        $this->assertSame(1, $previous['totals']['transactions_count']);
    }

    public function test_rollup_date_filters_use_real_bounds_when_midnight_is_skipped(): void
    {
        $fixture = $this->fixture();
        $fixture['organization']->update(['business_timezone' => 'America/Sao_Paulo']);
        $fixture['project']->financeScope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        foreach (['2018-11-04 02:59:59.000000', '2018-11-04 03:00:00.000000', '2018-11-05 02:00:00.000000'] as $index => $instant) {
            $transaction = $this->transaction($fixture, 'DST boundary '.$index, '100', $fixture['freelancerSub'], date: '2018-11-04');
            DB::table('scope_time_anchors')->where('entity_type', 'transaction')->where('entity_id', $transaction->id)
                ->where('field_key', 'transaction_date')->update(['instant_utc' => $instant, 'source_kind' => 'exact']);
        }
        $service = app(RollUpReportService::class);
        $previous = $service->handle($fixture['organization'], $fixture['user'], ['date_to' => '2018-11-03']);
        $day = $service->handle($fixture['organization'], $fixture['user'], ['date_from' => '2018-11-04', 'date_to' => '2018-11-04']);
        $following = $service->handle($fixture['organization'], $fixture['user'], ['date_from' => '2018-11-05']);
        $this->assertSame(1, $previous['totals']['transactions_count']);
        $this->assertSame(1, $day['totals']['transactions_count']);
        $this->assertSame(1, $following['totals']['transactions_count']);
    }

    public function test_rollup_uses_organization_date_for_filter_and_mapping_of_project_instant(): void
    {
        $fixture = $this->fixture();
        $fixture['organization']->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $fixture['project']->financeScope->update(['business_timezone' => 'America/Los_Angeles']);
        $transaction = $this->transaction($fixture, 'Boundary instant', '100', $fixture['freelancerSub'], date: '2026-12-16');
        \Illuminate\Support\Facades\DB::table('scope_time_anchors')->where('entity_type', 'transaction')
            ->where('entity_id', $transaction->id)->where('field_key', 'transaction_date')
            ->update(['instant_utc' => '2026-12-16 17:30:00.123456', 'source_kind' => 'exact']);
        foreach ([[$fixture['humanResourceSub'], '2026-12-16', '2026-12-16'],
            [$fixture['marketingSub'], '2026-12-17', null]] as [$target, $from, $to]) {
            \App\Models\FinanceCategoryMapping::create(['source_sub_category_id' => $fixture['freelancerSub']->id,
                'target_scope_id' => $fixture['organization']->id, 'target_sub_category_id' => $target->id,
                'mapping_type' => 'default', 'allocation_percent' => 100, 'priority' => 0,
                'effective_from' => $from, 'effective_to' => $to, 'created_by_user_id' => $fixture['user']->id]);
        }
        $report = app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user'],
            ['date_from' => '2026-12-17', 'date_to' => '2026-12-17']);
        $this->assertSame(1, $report['totals']['transactions_count']);
        $this->assertSame('Marketing', $report['rows'][0]['sub_category']);
        $this->assertSame('2026-12-17', $report['rows'][0]['transactions'][0]['transaction_date']);
        $this->assertSame('2026-12-16', $transaction->fresh()->transaction_date->toDateString());
        $previous = app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user'],
            ['date_from' => '2026-12-16', 'date_to' => '2026-12-16']);
        $this->assertSame(0, $previous['totals']['transactions_count']);

        $projectContext = \App\Finance\FinanceContext::project($fixture['project']);
        $projectReport = app(\App\Queries\TransactionReportQuery::class);
        $projectDay = $projectReport->filtered($fixture['user'],
            ['date_from' => '2026-12-16', 'date_to' => '2026-12-16'], true, $projectContext);
        $nextProjectDay = $projectReport->filtered($fixture['user'],
            ['date_from' => '2026-12-17', 'date_to' => '2026-12-17'], true, $projectContext);
        $this->assertTrue($projectDay->whereKey($transaction->id)->exists());
        $this->assertFalse($nextProjectDay->whereKey($transaction->id)->exists());
    }

    public function test_project_timezone_change_keeps_org_report_date_and_mapping_at_the_same_instant(): void
    {
        $fixture = $this->fixture();
        $scope = $fixture['project']->financeScope;
        $fixture['organization']->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $owner = $fixture['owner'];
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $owner->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'project_id' => $fixture['project']->id,
            'name' => 'timezone-change-project-owner', 'guard_name' => 'web']);
        $role->givePermissionTo(['projects.update', 'transactions.view', 'accounts.view']);
        app(PermissionProvider::class)->assignRole($owner, $scope, $role->id);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $fixture['freelancerSub']->id],
        ]);
        $transaction = $this->transaction($fixture, 'Boundary after conversion', '100', $fixture['freelancerSub'], date: '2026-12-17');
        foreach ([[$fixture['humanResourceSub'], '2026-12-16', '2026-12-16'],
            [$fixture['marketingSub'], '2026-12-17', null]] as [$target, $from, $to]) {
            \App\Models\FinanceCategoryMapping::create(['source_sub_category_id' => $fixture['freelancerSub']->id,
                'target_scope_id' => $fixture['organization']->id, 'target_sub_category_id' => $target->id,
                'mapping_type' => 'default', 'allocation_percent' => 100, 'priority' => 0,
                'effective_from' => $from, 'effective_to' => $to, 'created_by_user_id' => $fixture['user']->id]);
        }
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $apply = app(\App\Services\Scopes\TimezoneChangeApplyProject::class);
        $report = app(RollUpReportService::class);
        foreach (['America/Los_Angeles' => '2026-12-16', 'Asia/Ho_Chi_Minh' => '2026-12-17'] as $timezone => $projectDate) {
            $preview = $registry->create($scope->fresh(), $owner, $timezone);
            $apply->confirm($preview['preview_id'], $owner, (string) \Illuminate\Support\Str::uuid());
            $this->assertSame($projectDate, $transaction->fresh()->transaction_date->toDateString());
            $current = $report->handle($fixture['organization'], $fixture['user'],
                ['date_from' => '2026-12-17', 'date_to' => '2026-12-17']);
            $this->assertSame(1, $current['totals']['transactions_count']);
            $this->assertSame('Marketing', $current['rows'][0]['sub_category']);
            $this->assertSame('2026-12-17', $current['rows'][0]['transactions'][0]['transaction_date']);
            $previous = $report->handle($fixture['organization'], $fixture['user'],
                ['date_from' => '2026-12-16', 'date_to' => '2026-12-16']);
            $this->assertSame(0, $previous['totals']['transactions_count']);
        }
    }

    public function test_org_timezone_change_moves_mapping_boundaries_and_report_date_together(): void
    {
        $fixture = $this->fixture();
        $organization = $fixture['organization'];
        $organization->update(['business_timezone' => 'Asia/Ho_Chi_Minh', 'owner_user_id' => $fixture['owner']->id]);
        $fixture['project']->financeScope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $this->grantOrganizationRollup($fixture['owner'], $organization);
        $this->grantProjectReportAccess($fixture['owner'], $fixture['project']);
        $transaction = $this->transaction($fixture, 'Organization conversion', '100', $fixture['freelancerSub'], date: '2026-12-17');
        foreach ([[$fixture['humanResourceSub'], '2026-12-16', '2026-12-16'],
            [$fixture['marketingSub'], '2026-12-17', null]] as [$target, $from, $to]) {
            \App\Models\FinanceCategoryMapping::create(['source_sub_category_id' => $fixture['freelancerSub']->id,
                'target_scope_id' => $organization->id, 'target_sub_category_id' => $target->id,
                'mapping_type' => 'default', 'allocation_percent' => 100, 'priority' => 0,
                'effective_from' => $from, 'effective_to' => $to, 'created_by_user_id' => $fixture['user']->id]);
        }
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $apply = app(\App\Services\Scopes\TimezoneChangeApplyOrganization::class);
        $report = app(RollUpReportService::class);
        foreach (['America/Los_Angeles' => '2026-12-16', 'Asia/Ho_Chi_Minh' => '2026-12-17'] as $timezone => $orgDate) {
            $preview = $registry->create($organization->fresh(), $fixture['owner'], $timezone);
            $apply->confirm($preview['preview_id'], $fixture['owner'], (string) \Illuminate\Support\Str::uuid());
            $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
            // A controller may have loaded the scope before the change commits.
            $current = $report->handle($organization, $fixture['user'], ['date_from' => $orgDate, 'date_to' => $orgDate]);
            $this->assertSame(1, $current['totals']['transactions_count']);
            $this->assertSame('Marketing', $current['rows'][0]['sub_category']);
            $this->assertSame($orgDate, $current['rows'][0]['transactions'][0]['transaction_date']);
        }
    }

    public function test_org_owner_can_change_timezone_without_exposing_project_mapping_details(): void
    {
        $fixture = $this->fixture();
        $organization = $fixture['organization'];
        $organization->update(['business_timezone' => 'Asia/Ho_Chi_Minh', 'owner_user_id' => $fixture['owner']->id]);
        $this->grantOrganizationRollup($fixture['owner'], $organization);
        $mapping = \App\Models\FinanceCategoryMapping::create(['source_sub_category_id' => $fixture['freelancerSub']->id,
            'target_scope_id' => $organization->id, 'target_sub_category_id' => $fixture['marketingSub']->id,
            'mapping_type' => 'default', 'allocation_percent' => 100, 'priority' => 0,
            'effective_from' => '2026-12-17', 'created_by_user_id' => $fixture['user']->id]);
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $preview = $registry->create($organization->fresh(), $fixture['owner'], 'America/Los_Angeles');
        foreach ([$preview, $registry->read($preview['preview_id'], $fixture['owner'])] as $publicPreview) {
            $this->assertArrayNotHasKey('finance_category_mappings', $publicPreview['counts']);
            $this->assertFalse(collect($publicPreview['changes'])->contains(fn (array $row): bool => $row['entity_type'] === 'finance_category_mapping'));
            $this->assertFalse(collect($publicPreview['exceptions'])->contains(fn (array $row): bool => ($row['entity_type'] ?? null) === 'finance_category_mapping'));
        }
        app(\App\Services\Scopes\TimezoneChangeApplyOrganization::class)->confirm($preview['preview_id'], $fixture['owner'], (string) \Illuminate\Support\Str::uuid());
        $this->assertSame('2026-12-16', $mapping->fresh()->effective_from->toDateString());
        $this->assertSame('America/Los_Angeles', $organization->fresh()->business_timezone);
    }

    public function test_hidden_mapping_exception_blocks_change_without_disclosing_details(): void
    {
        $fixture = $this->fixture();
        $organization = $fixture['organization'];
        $organization->update(['business_timezone' => 'Asia/Ho_Chi_Minh', 'owner_user_id' => $fixture['owner']->id]);
        $this->grantOrganizationRollup($fixture['owner'], $organization);
        $mapping = \App\Models\FinanceCategoryMapping::create(['source_sub_category_id' => $fixture['freelancerSub']->id,
            'target_scope_id' => $organization->id, 'target_sub_category_id' => $fixture['marketingSub']->id,
            'mapping_type' => 'default', 'allocation_percent' => 100, 'priority' => 0,
            'effective_from' => '2026-12-17', 'created_by_user_id' => $fixture['user']->id]);
        DB::table('scope_time_anchors')->where('entity_type', 'finance_category_mapping')->where('entity_id', $mapping->id)->delete();
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $preview = $registry->create($organization->fresh(), $fixture['owner'], 'America/Los_Angeles');
        $this->assertSame([['code' => 'restricted_dependency_exception']], $preview['exceptions']);
        try {
            app(\App\Services\Scopes\TimezoneChangeApplyOrganization::class)->confirm($preview['preview_id'], $fixture['owner'], (string) \Illuminate\Support\Str::uuid());
            $this->fail('The hidden mapping exception must block confirmation.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('preview', $exception->errors());
        }
        $this->assertSame('Asia/Ho_Chi_Minh', $organization->fresh()->business_timezone);
        $this->assertSame('2026-12-17', $mapping->fresh()->effective_from->toDateString());
    }

    public function test_rollup_waits_for_authorized_scope_change_but_does_not_disclose_hidden_project(): void
    {
        $fixture = $this->fixture();
        $this->grantOrganizationRollup($fixture['owner'], $fixture['organization']);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => (string) \Illuminate\Support\Str::uuid(),
            'run_type' => 'timezone_change', 'status' => 'applying', 'rule_version' => 'timezone-1',
            'scope_id' => $fixture['project']->finance_scope_id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $fixture['project']->finance_scope_id)->update(['active_change_id' => $run]);
        $report = app(RollUpReportService::class);
        $hidden = $report->handle($fixture['organization'], $fixture['owner']);
        $this->assertSame(0, $hidden['totals']['transactions_count']);
        try {
            $report->handle($fixture['organization'], $fixture['user']);
            $this->fail('A visible Project being converted must pause the whole roll-up.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        DB::table('finance_scopes')->where('id', $fixture['organization']->id)->update(['active_change_id' => $run]);
        try {
            $report->handle($fixture['organization'], $fixture['owner']);
            $this->fail('An Org being converted must pause its roll-up.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    public function test_date_only_projects_to_organization_date_and_legacy_read_does_not_write_anchor(): void
    {
        $fixture = $this->fixture();
        $fixture['organization']->update(['business_timezone' => 'America/Los_Angeles']);
        $fixture['project']->financeScope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $transaction = $this->transaction($fixture, 'Date only boundary', '100', $fixture['freelancerSub'], date: '2026-12-17');
        $filter = ['date_from' => '2026-12-16', 'date_to' => '2026-12-16'];
        $report = app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user'], $filter);
        $this->assertSame(1, $report['totals']['transactions_count']);
        $this->assertSame('2026-12-16', $report['rows'][0]['transactions'][0]['transaction_date']);
        $fixture['project']->financeScope->update(['metadata' => ['timezone_provenance' => [
            'zone' => 'Asia/Ho_Chi_Minh', 'source' => 'confirmed legacy configuration',
            'confirmed_by_user_id' => $fixture['owner']->id, 'confirmed_at' => '2026-12-22T00:00:00Z',
        ]]]);
        \Illuminate\Support\Facades\DB::table('scope_time_anchors')->where('entity_type', 'transaction')
            ->where('entity_id', $transaction->id)->delete();
        $legacy = app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user'], $filter);
        $this->assertSame(1, $legacy['totals']['transactions_count']);
        $this->assertDatabaseMissing('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $transaction->id]);
    }

    public function test_unanchored_legacy_date_without_provenance_is_not_assumed_from_scope_timezone(): void
    {
        $fixture = $this->fixture();
        $transaction = $this->transaction($fixture, 'Unverified legacy date', '100', $fixture['freelancerSub']);
        \Illuminate\Support\Facades\DB::table('scope_time_anchors')->where('entity_type', 'transaction')
            ->where('entity_id', $transaction->id)->delete();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user']);
    }

    public function test_rollup_rejects_unanchored_legacy_transaction_without_a_known_source_timezone(): void
    {
        $fixture = $this->fixture();
        $transaction = $this->transaction($fixture, 'Unknown zone', '100', $fixture['freelancerSub']);
        \Illuminate\Support\Facades\DB::table('scope_time_anchors')->where('entity_type', 'transaction')
            ->where('entity_id', $transaction->id)->delete();
        $fixture['project']->financeScope->forceFill(['business_timezone' => null])->save();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user']);
    }

    public function test_organization_rollup_excludes_project_finances_without_project_membership(): void
    {
        $fixture = $this->fixture();
        $actor = User::factory()->create();
        $this->grantOrganizationRollup($actor, $fixture['organization']);
        $this->transaction($fixture, 'Project expense without access', '300', $fixture['freelancerSub']);

        $report = app(RollUpReportService::class)->handle($fixture['organization'], $actor);

        $this->assertSame(0, $report['totals']['transactions_count']);
        $this->assertSame([], $report['rows']);
        $this->assertStringNotContainsString('Project expense without access', json_encode($report));
    }

    public function test_organization_rollup_respects_project_category_grants(): void
    {
        $fixture = $this->fixture();
        $this->grantOrganizationRollup($fixture['user'], $fixture['organization']);
        $role = Role::query()
            ->where('finance_scope_id', $fixture['project']->finance_scope_id)
            ->where('name', 'project-rollup-reporter')
            ->firstOrFail();
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $fixture['freelancerSub']->id],
        ]);
        $this->transaction($fixture, 'Allowed expense', '100', $fixture['freelancerSub']);
        $this->transaction($fixture, 'Restricted expense', '300', $fixture['toolingSub']);

        $report = app(RollUpReportService::class)->handle($fixture['organization'], $fixture['user']);

        $this->assertSame(1, $report['totals']['transactions_count']);
        $this->assertSame('100.000', $report['totals_by_currency']['VND']['expense_total']);
        $this->assertStringNotContainsString('Restricted expense', json_encode($report));
    }

    public function test_project_membership_and_transaction_permission_do_not_grant_report_access(): void
    {
        $fixture = $this->fixture();
        $actor = User::factory()->create();
        $this->grantOrganizationRollup($actor, $fixture['organization']);
        $role = Role::create([
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'name' => 'transaction-only',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo('transactions.view');
        FinanceScopeMember::create([
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'user_id' => $actor->id,
            'status' => 'active',
        ]);
        app(PermissionProvider::class)->assignRole($actor, $fixture['project']->financeScope, $role->id);
        $this->transaction($fixture, 'Transaction-only expense', '300', $fixture['freelancerSub']);

        $report = app(RollUpReportService::class)->handle($fixture['organization'], $actor);

        $this->assertSame(0, $report['totals']['transactions_count']);
        $this->assertSame([], $report['rows']);
    }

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
        $this->grantProjectReportAccess($fixture['owner'], $fixture['project']);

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
        $fixture['project']->financeScope->update(['currency_code' => null]); // Legacy mixed-currency data.
        $usdAccount = \Tests\Support\LegacyCurrencyFixture::account([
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
        $upcoming->status = 'upcoming';
        \Tests\Support\LegacyCurrencyFixture::saveTransaction($upcoming);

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
        $outsideAccount = \Tests\Support\LegacyCurrencyFixture::account([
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
        $fixture = $this->fixture('USD');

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
        $this->grantProjectReportAccess($actor, $fixture['project']);
        $account = \Tests\Support\LegacyCurrencyFixture::account([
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

    public function test_rollup_keeps_project_conversion_separate_from_organization_currency(): void
    {
        $fixture = $this->fixture();
        $actor = User::factory()->create();
        $this->grantOrganizationRollup($actor, $fixture['organization']);
        $this->grantProjectReportAccess($actor, $fixture['project']);
        $account = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $actor->id, 'finance_scope_id' => $fixture['organization']->id,
            'name' => 'Organization wallet', 'currency' => 'VND', 'opening_balance' => '0']);
        Transaction::recordForCurrency('VND', [
            'created_by_user_id' => $actor->id, 'finance_scope_id' => $fixture['organization']->id,
            'account_id' => $account->id, 'sub_category_id' => $fixture['humanResourceSub']->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Organization expense',
            'amount' => '50', 'transaction_date' => '2026-07-10']);
        $this->transaction($fixture, 'Project expense', '100', $fixture['freelancerSub']);
        $role = Role::query()->where('finance_scope_id', $fixture['project']->finance_scope_id)
            ->where('name', 'project-rollup-reporter')->firstOrFail();
        $role->givePermissionTo(['projects.update', 'transactions.view', 'accounts.view']);
        FinanceScopeMember::create(['finance_scope_id' => $fixture['project']->finance_scope_id,
            'user_id' => $fixture['owner']->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($fixture['owner'], $fixture['project']->financeScope, $role->id);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\StandaloneCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($fixture['project']->financeScope->fresh(), $fixture['owner'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $fixture['owner'], 'rollup-project-conversion');
        $report = app(RollUpReportService::class)->handle($fixture['organization'], $actor);
        $this->assertNull($report['totals']['expense_total']);
        $this->assertSame('50.000', $report['totals_by_currency']['VND']['expense_total']);
        $this->assertSame('4.000', $report['totals_by_currency']['USD']['expense_total']);
        $this->assertSame(2, $report['totals']['transactions_count']);
    }

    public function test_rollup_filters_currency_and_direction_before_totals(): void
    {
        $fixture = $this->fixture();
        $this->transaction($fixture, 'VND expense', '100', $fixture['freelancerSub']);
        $fixture['project']->financeScope->update(['currency_code' => null]); // Legacy mixed-currency data.
        $usd = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $fixture['user']->id, 'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id, 'name' => 'USD wallet', 'currency' => 'USD']);
        \Tests\Support\LegacyCurrencyFixture::recordForCurrency('USD', ['created_by_user_id' => $fixture['user']->id,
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
    private function fixture(string $currency = 'VND'): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $user = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $owner->id,
            'name' => 'Project CRM',
            'code' => 'CRM', 'currency_code' => $currency,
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
        $account = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
            'currency' => $currency,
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

    private function grantProjectReportAccess(User $user, Project $project): void
    {
        $role = Role::query()
            ->where('finance_scope_id', $project->finance_scope_id)
            ->where('name', 'project-rollup-reporter')
            ->firstOrFail();
        FinanceScopeMember::create([
            'finance_scope_id' => $project->finance_scope_id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        app(PermissionProvider::class)->assignRole($user, $project->financeScope, $role->id);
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
        return \Tests\Support\LegacyCurrencyFixture::transaction([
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
