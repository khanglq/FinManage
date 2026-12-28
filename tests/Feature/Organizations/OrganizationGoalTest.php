<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\FinanceScopeMember;
use App\Models\Goal;
use App\Models\Role;
use App\Models\User;
use App\Services\Organizations\OrganizationLifecycleService;
use App\Services\Scopes\OrganizationScopeService;
use App\Services\Scopes\WorkspaceEntryResolver;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationGoalTest extends TestCase
{
    use RefreshDatabase;

    public function test_organization_goal_dates_resolve_missing_midnight(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'DST goal org', 'code' => 'DST-GOAL-ORG', 'business_timezone' => 'America/Sao_Paulo']);
        $base = '/organizations/'.$scope->code.'/goals';
        $choice = ['time' => '01:00:00', 'offset_seconds' => -7200];
        $this->actingAs($owner)->getJson($base.'/date-resolution?date=2018-11-04&time=01:00:00&scope_settings_version=0')
            ->assertOk()->assertJsonPath('candidates.0.offset_seconds', -7200);
        $payload = ['name' => 'Org DST goal', 'opening_amount' => '0', 'target_amount' => '1000', 'target_date' => '2018-11-04',
            'scope_settings_version' => 0, 'date_resolutions' => ['target_date' => $choice]];
        $this->postJson($base, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $goal = Goal::where('finance_scope_id', $scope->id)->firstOrFail();
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $scope->id, 'entity_type' => 'goal', 'entity_id' => $goal->id,
            'field_key' => 'target_date', 'source_kind' => 'explicit_local', 'instant_utc' => '2018-11-04 03:00:00.000000']);
        $deposit = ['amount' => '100', 'recorded_on' => '2018-11-04', 'idempotency_key' => 'org-dst-deposit',
            'scope_settings_version' => 0, 'date_resolutions' => ['recorded_on' => $choice]];
        $invalid = $deposit;
        $invalid['date_resolutions']['recorded_on']['offset_seconds'] = -10800;
        $this->postJson($base.'/'.$goal->id.'/deposit', $invalid)->assertUnprocessable()->assertJsonValidationErrors('recorded_on');
        $this->assertSame('0.000', $goal->fresh()->deposit_amount);
        $this->postJson($base.'/'.$goal->id.'/deposit', $deposit)->assertRedirect()->assertSessionHasNoErrors();
        $history = \App\Models\GoalProgressHistory::query()->where('goal_id', $goal->id)->firstOrFail();
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $scope->id, 'entity_type' => 'goal_progress_history',
            'entity_id' => $history->id, 'field_key' => 'recorded_on', 'instant_utc' => '2018-11-04 03:00:00.000000', 'source_kind' => 'explicit_local']);
        $this->postJson($base.'/'.$goal->id.'/deposit', $deposit)->assertRedirect();
        $this->assertSame('100.000', $goal->fresh()->deposit_amount);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['settings_version' => 1]);
        $this->getJson($base.'/date-resolution?date=2018-11-04&time=01:00:00&scope_settings_version=0')
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->actingAs(User::factory()->create())->getJson($base.'/date-resolution?date=2018-11-04&time=01:00:00&scope_settings_version=1')->assertNotFound();
    }

    public function test_organization_goal_and_deposit_reject_stale_scope_settings(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Goal zone', 'code' => 'GOAL-ZONE']);
        $url = '/organizations/'.$scope->code.'/goals';
        $data = ['name' => 'Org goal', 'opening_amount' => '0', 'target_amount' => '100', 'target_date' => '2026-12-17'];
        $this->actingAs($owner)->post($url, $data)->assertSessionHasNoErrors();
        $goal = Goal::where('finance_scope_id', $scope->id)->firstOrFail();
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['settings_version' => 1]);
        $this->postJson($url, [...$data, 'scope_settings_version' => 0])->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->putJson($url.'/'.$goal->id, [...$data, 'scope_settings_version' => 0])->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $deposit = ['amount' => '10', 'recorded_on' => '2026-12-17', 'idempotency_key' => 'org-zone-goal'];
        $this->postJson($url.'/'.$goal->id.'/deposit', [...$deposit, 'scope_settings_version' => 0])->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->put($url.'/'.$goal->id, [...$data, 'scope_settings_version' => 1])->assertSessionHasNoErrors();
        $this->post($url.'/'.$goal->id.'/deposit', [...$deposit, 'scope_settings_version' => 1])->assertSessionHasNoErrors();
        $this->post($url.'/'.$goal->id.'/deposit', [...$deposit, 'scope_settings_version' => 0])->assertSessionHasNoErrors();
        $this->assertSame('10.000', $goal->fresh()->deposit_amount);
    }

    public function test_organization_import_template_waits_while_scope_is_changing(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Changing template', 'code' => 'ORG-TEMPLATE-CHANGING']);
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        $this->actingAs($owner)->getJson('/organizations/'.$scope->code.'/transactions/import-template')->assertStatus(409);
    }

    public function test_organization_import_template_rejects_unknown_timezone(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Unknown template zone', 'code' => 'ORG-TEMPLATE-UNKNOWN']);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['business_timezone' => null]);
        $this->actingAs($owner)->getJson('/organizations/'.$scope->code.'/transactions/import-template')->assertStatus(409);
    }

    public function test_organization_import_template_uses_organization_business_date(): void
    {
        \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-31 18:00:00', 'UTC'));
        try {
            $this->seed(PermissionSeeder::class);
            $owner = User::factory()->create(['status' => 'active']);
            $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Template', 'code' => 'ORG-TEMPLATE-ZONE',
                'business_timezone' => 'Asia/Ho_Chi_Minh']);
            $csv = $this->actingAs($owner)->get('/organizations/'.$scope->code.'/transactions/import-template')
                ->assertOk()->streamedContent();
            $this->assertStringContainsString('2027-01-01', $csv);
        } finally {
            \Carbon\CarbonImmutable::setTestNow();
        }
    }

    public function test_organization_monthly_export_rechecks_revoked_permission_before_streaming(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Monthly permission', 'code' => 'ORG-MONTHLY-PERMISSION']);
        $response = $this->actingAs($owner)->get('/organizations/'.$scope->code.'/reports/export/monthly')->assertOk();
        Role::query()->where('finance_scope_id', $scope->id)->where('name', 'organization-owner')->firstOrFail()
            ->revokePermissionTo('reports.monthly.view');
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('A revoked report permission must prevent CSV publication.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $inner = $exception->getInnerException();
            $this->assertInstanceOf(\Symfony\Component\HttpKernel\Exception\HttpException::class, $inner);
            $this->assertSame(403, $inner->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    public function test_organization_aggregate_report_exports_wait_when_scope_is_changing(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Aggregate fence', 'code' => 'ORG-AGGREGATE-FENCE']);
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        $this->actingAs($owner);
        foreach (['monthly', 'income-vs-expense', 'categories', 'transactions', 'income', 'expense', 'upcoming-income', 'upcoming-expense'] as $report) {
            $this->getJson('/organizations/'.$scope->code.'/reports/export/'.$report)->assertStatus(409);
        }
    }

    public function test_organization_monthly_export_rechecks_scope_before_streaming(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Monthly fence', 'code' => 'ORG-MONTHLY-FENCE']);
        $response = $this->actingAs($owner)->get('/organizations/'.$scope->code.'/reports/export/monthly')->assertOk();
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('A changing organization must not stream the monthly report.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $inner = $exception->getInnerException();
            $this->assertInstanceOf(\Symfony\Component\HttpKernel\Exception\HttpException::class, $inner);
            $this->assertSame(409, $inner->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    public function test_organization_account_report_export_recomputes_after_balance_permission_is_revoked(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Report grants', 'code' => 'ORG-REPORT-GRANTS']);
        Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Grant wallet', 'opening_balance' => '12345', 'currency' => 'VND', 'is_active' => true]);
        $response = $this->actingAs($owner)->get('/organizations/'.$scope->code.'/reports/export/accounts')->assertOk();
        Role::query()->where('finance_scope_id', $scope->id)->where('name', 'organization-owner')->firstOrFail()
            ->revokePermissionTo('accounts.balance.view');
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Grant wallet', $csv);
        $this->assertStringNotContainsString('opening_balance', $csv);
        $this->assertStringNotContainsString('12345', $csv);
    }

    public function test_organization_account_report_export_rechecks_scope_before_streaming(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Report fence', 'code' => 'ORG-ACCOUNT-REPORT-FENCE']);
        $path = '/organizations/'.$scope->code.'/reports/export/accounts';
        $response = $this->actingAs($owner)->get($path)->assertOk();
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        $this->getJson($path)->assertStatus(409);
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('A changing organization must not stream the account report.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $inner = $exception->getInnerException();
            $this->assertInstanceOf(\Symfony\Component\HttpKernel\Exception\HttpException::class, $inner);
            $this->assertSame(409, $inner->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    public function test_organization_reader_refreshes_shared_timezone_from_the_locked_scope(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Timezone snapshot', 'code' => 'ORG-ZONE-SNAPSHOT']);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)
            ->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $changed = false;
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$changed, $scope): void {
            if ($changed || ! str_contains(strtolower($query->sql), 'model_has_roles')) return;
            $inReader = collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains(
                fn ($frame): bool => ($frame['class'] ?? null) === \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class
            );
            if (! $inReader) return;
            $changed = true;
            \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)
                ->update(['business_timezone' => 'America/Los_Angeles']);
        });

        $this->actingAs($owner)->get('/organizations/'.$scope->code.'/goals')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('activeScope.businessTimezone', 'America/Los_Angeles')
                ->where('availableScopes.active.businessTimezone', 'America/Los_Angeles'));
        $this->assertTrue($changed);
    }

    public function test_organization_account_detail_waits_when_the_scope_is_changing(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Detail fence', 'code' => 'ORG-DETAIL-FENCE']);
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Details', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
        $path = '/organizations/'.$scope->code.'/accounts/'.$account->id;
        $this->actingAs($owner)->get($path)->assertOk();
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        $this->getJson($path)->assertStatus(409);
    }

    public function test_organization_finance_readers_work_when_the_scope_is_stable(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Stable scope', 'code' => 'ORG-STABLE-READ']);
        $this->actingAs($owner);
        foreach (['accounts', 'budgets', 'goals', 'transactions', 'reports', 'reports/accounts', 'reports/monthly',
            'reports/income-vs-expense', 'reports/categories', 'reports/transactions', 'reports/income', 'reports/expense',
            'reports/upcoming-income', 'reports/upcoming-expense', 'calendar', 'calendar/events'] as $path) {
            $this->get('/organizations/'.$scope->code.'/'.$path)->assertOk();
        }
    }

    public function test_organization_finance_readers_wait_when_the_scope_is_changing(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Read fence', 'code' => 'ORG-READ-FENCE']);
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        $this->actingAs($owner);
        foreach (['accounts', 'budgets', 'goals', 'transactions', 'reports', 'reports/accounts', 'reports/monthly',
            'reports/income-vs-expense', 'reports/categories', 'reports/transactions', 'reports/income', 'reports/expense',
            'reports/upcoming-income', 'reports/upcoming-expense', 'calendar', 'calendar/events'] as $path) {
            $this->getJson('/organizations/'.$scope->code.'/'.$path)->assertStatus(409);
        }
    }

    public function test_legacy_goal_url_is_not_available(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $this->authorizeDefaultOrganizationForTest($user, ['goals.view', 'goals.create']);
        $this->actingAs($user)->get('/goals')->assertNotFound();
        $this->post('/goals', [])->assertStatus(405);
    }

    public function test_goal_operations_are_scoped_and_archiving_blocks_writes(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $service = app(OrganizationScopeService::class);
        $one = $service->create($owner, ['name' => 'One', 'code' => 'GOAL-ORG-ONE']);
        $two = $service->create($owner, ['name' => 'Two', 'code' => 'GOAL-ORG-TWO']);
        $account = Account::create(['finance_scope_id' => $one->id, 'created_by_user_id' => $owner->id,
            'name' => 'One account', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
        $otherAccount = Account::create(['finance_scope_id' => $two->id, 'created_by_user_id' => $owner->id,
            'name' => 'Other account', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
        $base = '/organizations/GOAL-ORG-ONE/goals';
        $this->actingAs($owner)->post($base, ['name' => 'Goal one', 'opening_amount' => '0', 'target_amount' => '100', 'account_id' => $account->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $goal = Goal::where('name', 'Goal one')->firstOrFail();
        $this->assertSame($one->id, $goal->finance_scope_id);
        $this->postJson($base, ['name' => 'Wrong account', 'opening_amount' => '0', 'target_amount' => '100', 'account_id' => $otherAccount->id])
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->post("$base/{$goal->id}/deposit", ['amount' => '25', 'recorded_on' => '2026-12-07', 'idempotency_key' => 'org-goal-1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('25.000', $goal->fresh()->deposit_amount);
        $this->put("$base/{$goal->id}", ['name' => 'Goal edited', 'opening_amount' => '10', 'target_amount' => '200', 'account_id' => $account->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('25.000', $goal->fresh()->deposit_amount);
        $this->assertSame('Goal edited', $goal->fresh()->name);
        $account->update(['is_active' => false]);
        $this->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page->where('accounts.0.id', $account->id)->where('accounts.0.assignable', false));
        $this->put($base.'/'.$goal->id, ['name' => 'Keep inactive account', 'opening_amount' => '10', 'target_amount' => '200', 'account_id' => $account->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($base, ['name' => 'Cannot use inactive account', 'opening_amount' => '0', 'target_amount' => '100', 'account_id' => $account->id])
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->postJson('/organizations/GOAL-ORG-TWO/goals/'.$goal->id.'/deposit', ['amount' => '1', 'recorded_on' => '2026-12-07', 'idempotency_key' => 'wrong-org'])
            ->assertNotFound();
        $this->get('/organizations/GOAL-ORG-TWO/goals')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Goals/Index')->has('goals', 0)->where('goalBasePath', '/organizations/GOAL-ORG-TWO/goals'));
        $this->putJson('/organizations/GOAL-ORG-TWO/goals/'.$goal->id, ['name' => 'Cross scope', 'opening_amount' => '0', 'target_amount' => '100'])->assertNotFound();
        $lifecycle = app(OrganizationLifecycleService::class);
        $lifecycle->update($owner, $one, $one->name, 'archived', $lifecycle->version($one));
        $this->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page->where('activeScope.writable', false)->has('goals', 1));
        $this->postJson($base, ['name' => 'Blocked', 'opening_amount' => '0', 'target_amount' => '100'])->assertNotFound();
        $this->postJson("$base/{$goal->id}/deposit", ['amount' => '1', 'recorded_on' => '2026-12-07', 'idempotency_key' => 'blocked'])
            ->assertNotFound();
        $this->assertSame('25.000', $goal->fresh()->deposit_amount);
    }

    public function test_system_admin_without_organization_membership_cannot_read_goals(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Private goals', 'code' => 'GOALS-PRIVATE']);
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $this->actingAs($admin)->get('/organizations/'.$scope->code.'/goals')->assertNotFound();
    }

    public function test_reader_cannot_write_and_revoked_membership_blocks_read(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $reader = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Reader', 'code' => 'GOALS-READER']);
        $member = FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $reader->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'goal-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('goals.view');
        app(PermissionProvider::class)->assignRole($reader, $scope, $role->id);
        $base = '/organizations/GOALS-READER/goals';
        $this->assertSame($base, app(WorkspaceEntryResolver::class)->organization($reader, $scope));

        $this->actingAs($reader)->get($base)->assertOk();
        $this->postJson($base, ['name' => 'Forbidden', 'opening_amount' => '0', 'target_amount' => '100'])->assertForbidden();
        $this->postJson($base, ['name' => ''])->assertForbidden();
        $this->assertDatabaseMissing('goals', ['finance_scope_id' => $scope->id, 'name' => 'Forbidden']);
        $member->update(['status' => 'inactive']);
        $this->get($base)->assertNotFound();
    }
}
