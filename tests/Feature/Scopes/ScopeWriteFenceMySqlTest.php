<?php

namespace Tests\Feature\Scopes;

use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScopeWriteFenceMySqlTest extends TestCase
{
    public function test_personal_team_payment_waits_for_timezone_change_and_rechecks_version_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $team = app(\App\Services\Teams\TeamScopeService::class)->createTeam($owner, ['name' => 'Payment race team']);
        app(\App\Services\Teams\TeamScopeService::class)->addAcceptedMember($team, $member, 'team-member');
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $personal->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $accountData = ['type' => 'cash', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true];
        $teamAccount = \App\Models\Account::create([...$accountData, 'finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id, 'name' => 'Team cash']);
        $personalAccount = \App\Models\Account::create([...$accountData, 'finance_scope_id' => $personal->id, 'created_by_user_id' => $member->id, 'name' => 'Personal cash']);
        $teamCategory = \App\Models\Category::create(['finance_scope_id' => $team->id, 'name' => 'Team income', 'type' => 'income', 'is_active' => true]);
        $teamLeaf = \App\Models\SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $teamCategory->id, 'name' => 'Team income leaf', 'depth' => 0, 'path' => '/', 'is_active' => true]);
        $personalCategory = \App\Models\Category::create(['finance_scope_id' => $personal->id, 'name' => 'Personal expense', 'type' => 'expense', 'is_active' => true]);
        $personalLeaf = \App\Models\SubCategory::create(['finance_scope_id' => $personal->id, 'category_id' => $personalCategory->id, 'name' => 'Personal expense leaf', 'depth' => 0, 'path' => '/', 'is_active' => true]);
        \App\Models\Role::where('finance_scope_id', $team->id)->get()->each(fn ($role) => \App\Models\RoleCategoryPermission::firstOrCreate(['role_id' => $role->id, 'category_id' => $teamCategory->id]));
        app(\App\Services\Teams\TeamContributionSettingService::class)->update($team, $owner, $teamAccount->id, $teamLeaf->id);
        $batch = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-07-01', 'period_end' => '2026-07-31', 'currency' => 'VND', 'status' => 'closed', 'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        $settlement = \App\Models\TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id, 'member_user_id' => $member->id, 'amount_due' => '100', 'amount_paid' => '0', 'status' => 'open']);
        $teamExpense = \App\Models\Category::create(['finance_scope_id' => $team->id, 'name' => 'Team expense', 'type' => 'expense', 'is_active' => true]);
        $expenseLeaf = \App\Models\SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $teamExpense->id, 'name' => 'Team expense leaf', 'depth' => 0, 'path' => '/', 'is_active' => true]);
        $expense = \App\Models\Transaction::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id,
            'account_id' => $teamAccount->id, 'sub_category_id' => $expenseLeaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Debt expense', 'amount' => '100', 'transaction_date' => '2026-07-01']);
        \App\Models\TeamTransactionSplit::create(['transaction_id' => $expense->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $member->id, 'team_member_settlement_id' => $settlement->id,
            'created_by_user_id' => $owner->id, 'amount' => '100', 'status' => 'included']);
        $goal = \App\Models\Goal::create(['finance_scope_id' => $personal->id, 'created_by_user_id' => $member->id, 'name' => 'Payment race goal', 'target_amount' => '100', 'target_date' => '2026-12-17']);
        $payment = app(\App\Services\Teams\TeamSettlementPaymentService::class);
        $payload = ['idempotency_key' => (string) \Illuminate\Support\Str::uuid(), 'personal_account_id' => $personalAccount->id,
            'personal_sub_category_id' => $personalLeaf->id, 'paid_at' => '2026-08-02', 'scope_settings_version' => 0, 'linked_settings_version' => 0];
        $preview = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class)->create($personal->fresh(), $member, 'America/Los_Angeles');
        config(['database.connections.mysql_payment_timezone_second' => $config]);
        DB::connection('mysql_payment_timezone_second')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $attempted = false;
        $blocked = false;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$attempted, &$blocked, $payment, $settlement, $member, $payload): void {
            if ($attempted || $event->connectionName !== 'mysql' || ! preg_match('/^update [`"]?goals[`"]? set/i', $event->sql)) return;
            $attempted = true;
            DB::setDefaultConnection('mysql_payment_timezone_second');
            try {
                $payment->submitPayment($settlement, '20', $member, $payload, 'personal');
            } catch (\Throwable $exception) {
                $query = $exception;
                while ($query && ! $query instanceof QueryException) $query = $query->getPrevious();
                if (! $query instanceof QueryException || (int) ($query->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        app(\App\Services\Scopes\TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $member, (string) \Illuminate\Support\Str::uuid());
        $this->assertTrue($attempted);
        $this->assertTrue($blocked);
        $this->assertSame('2026-12-16', $goal->fresh()->target_date->toDateString());
        try {
            $payment->submitPayment($settlement, '20', $member, $payload, 'personal');
            $this->fail('The payment form must be stale after the timezone change.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('scope_settings_version', $exception->errors(), json_encode($exception->errors(), JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame(0, $settlement->payments()->count());
        $created = $payment->submitPayment($settlement, '20', $member, [...$payload, 'scope_settings_version' => 1], 'personal');
        $this->assertNotNull($created->id);
        $this->assertSame(1, $settlement->payments()->count());
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $back = $registry->create($personal->fresh(), $member, 'Asia/Ho_Chi_Minh');
        $backKey = (string) \Illuminate\Support\Str::uuid();
        DB::setDefaultConnection('mysql_payment_timezone_second');
        try {
            $payment->submitPayment($settlement, '20', $member,
                [...$payload, 'scope_settings_version' => 1, 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()], 'personal');
        } finally {
            DB::setDefaultConnection('mysql');
        }
        try {
            app(\App\Services\Scopes\TimezoneChangeApplyPersonal::class)->confirm($back['preview_id'], $member, $backKey);
            $this->fail('A payment committed after preview must invalidate the timezone change.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame(2, $settlement->payments()->count());
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $backKey]);
        $this->assertSame('America/Los_Angeles', $personal->fresh()->business_timezone);
    }

    public function test_two_timezone_confirmations_do_not_publish_concurrently_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $goal = \App\Models\Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Concurrent goal', 'target_amount' => '100', 'target_date' => '2026-12-17']);
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $service = app(\App\Services\Scopes\TimezoneChangeApplyPersonal::class);
        $first = $registry->create($scope, $owner, 'America/Los_Angeles');
        $second = $registry->create($scope, $owner, 'Asia/Tokyo');
        $firstKey = (string) \Illuminate\Support\Str::uuid();
        $secondKey = (string) \Illuminate\Support\Str::uuid();
        config(['database.connections.mysql_timezone_confirm_second' => $config]);
        DB::connection('mysql_timezone_confirm_second')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = false;
        $attempted = false;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$blocked, &$attempted, $service, $second, $owner, $secondKey): void {
            if ($attempted || $event->connectionName !== 'mysql' || ! preg_match('/^update [`"]?goals[`"]? set/i', $event->sql)) return;
            $attempted = true;
            DB::setDefaultConnection('mysql_timezone_confirm_second');
            try {
                $service->confirm($second['preview_id'], $owner, $secondKey);
            } catch (\Throwable $exception) {
                $query = $exception;
                while ($query && ! $query instanceof QueryException) $query = $query->getPrevious();
                if (! $query instanceof QueryException || (int) ($query->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $result = $service->confirm($first['preview_id'], $owner, $firstKey);
        $this->assertTrue($attempted);
        $this->assertTrue($blocked);
        $this->assertSame('published', $result['status']);
        $this->assertSame('2026-12-16', $goal->fresh()->target_date->toDateString());
        $this->assertSame('America/Los_Angeles', $scope->fresh()->business_timezone);
        try {
            $service->confirm($second['preview_id'], $owner, $secondKey);
            $this->fail('The competing preview must become stale after the first change.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $secondKey]);
        $this->assertSame(1, (int) $scope->fresh()->settings_version);
    }

    public function test_project_list_keeps_date_and_scope_version_in_one_mysql_snapshot(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Snapshot project',
            'code' => 'SNAPSHOT-PROJECT', 'starts_at' => '2026-12-17']);
        $scope = $project->financeScope;
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $owner->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id,
            'name' => 'project-snapshot-role', 'guard_name' => 'web']);
        $role->givePermissionTo('projects.update');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($owner, $scope, $role->id);
        config(['database.connections.mysql_project_snapshot_second' => $config]);
        $changed = false;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$changed, $project, $scope): void {
            if ($changed || $event->connectionName !== 'mysql' || $event->connection->transactionLevel() < 1
                || ! preg_match('/^select .* from [`"]?projects[`"]?/i', $event->sql)) return;
            $changed = true;
            DB::connection('mysql_project_snapshot_second')->transaction(function () use ($project, $scope): void {
                DB::connection('mysql_project_snapshot_second')->table('projects')->where('id', $project->id)->update(['starts_at' => '2026-12-16']);
                DB::connection('mysql_project_snapshot_second')->table('finance_scopes')->where('id', $scope->id)->update(['settings_version' => 1, 'business_timezone' => 'America/Los_Angeles']);
            });
        });
        $this->actingAs($owner)->get('/projects')->assertOk()->assertInertia(fn ($page) => $page
            ->where('projects.0.starts_at', '2026-12-17')->where('projects.0.settings_version', 0));
        $this->assertTrue($changed);
        $this->assertSame('2026-12-16', $project->fresh()->starts_at->toDateString());
        $this->assertSame(1, (int) $scope->fresh()->settings_version);
    }

    public function test_project_timezone_and_parent_writer_serialize_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project lock',
            'code' => 'PROJECT-LOCK', 'starts_at' => '2026-12-17']);
        $scope = $project->financeScope;
        $parentId = (int) $scope->parent_scope_id;
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $owner->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id,
            'name' => 'project-lock-role', 'guard_name' => 'web']);
        $role->givePermissionTo('projects.update');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($owner, $scope, $role->id);
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $service = app(\App\Services\Scopes\TimezoneChangeApplyProject::class);
        $preview = $registry->create($scope, $owner, 'America/Los_Angeles');
        $key = (string) \Illuminate\Support\Str::uuid();
        config(['database.connections.mysql_project_timezone_second' => $config]);
        DB::connection('mysql_project_timezone_second')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $confirmBlocked = false;
        app(ScopeWriteFence::class)->run([$parentId], function () use ($service, $preview, $owner, $key, &$confirmBlocked): void {
            DB::setDefaultConnection('mysql_project_timezone_second');
            try {
                $service->confirm($preview['preview_id'], $owner, $key);
            } catch (\Throwable $exception) {
                $query = $exception;
                while ($query && ! $query instanceof QueryException) $query = $query->getPrevious();
                if (! $query instanceof QueryException || (int) ($query->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $confirmBlocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $this->assertTrue($confirmBlocked);
        try {
            $service->confirm($preview['preview_id'], $owner, $key);
            $this->fail('A parent write must invalidate the Project preview.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
            $this->assertTrue(true);
        }
        $fresh = $registry->create($scope->fresh(), $owner, 'America/Los_Angeles');
        $parentBlocked = false;
        $injected = false;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use ($parentId, &$parentBlocked, &$injected): void {
            if ($injected || ! preg_match('/update [`"]?projects[`"]? set/i', $event->sql)) return;
            $injected = true;
            DB::setDefaultConnection('mysql_project_timezone_second');
            try {
                app(ScopeWriteFence::class)->run([$parentId], fn () => DB::table('finance_scopes')->where('id', $parentId)->update(['name' => 'Concurrent parent write']));
            } catch (\Throwable $exception) {
                $query = $exception;
                while ($query && ! $query instanceof QueryException) $query = $query->getPrevious();
                if (! $query instanceof QueryException || (int) ($query->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $parentBlocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $result = $service->confirm($fresh['preview_id'], $owner, (string) \Illuminate\Support\Str::uuid());
        $this->assertTrue($injected);
        $this->assertTrue($parentBlocked);
        $this->assertSame('published', $result['status']);
        $this->assertSame('2026-12-16', $project->fresh()->starts_at->toDateString());
    }

    public function test_organization_timezone_preview_redacts_project_data_after_grant_is_revoked_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $organization = app(\App\Services\Scopes\OrganizationScopeService::class)->create($owner,
            ['name' => 'Mapping preview org', 'code' => 'MAPPING-PREVIEW-ORG', 'business_timezone' => 'Asia/Ho_Chi_Minh']);
        $project = \App\Models\FinanceScope::create(['type' => 'project', 'parent_scope_id' => $organization->id,
            'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id, 'name' => 'Mapping source',
            'code' => 'MAPPING-PREVIEW-PROJECT', 'status' => 'active', 'business_timezone' => 'Asia/Ho_Chi_Minh']);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->id, 'user_id' => $owner->id, 'status' => 'active']);
        $sourceCategory = \App\Models\Category::create(['finance_scope_id' => $project->id, 'name' => 'Source category', 'type' => 'expense']);
        $source = \App\Models\SubCategory::create(['finance_scope_id' => $project->id, 'category_id' => $sourceCategory->id, 'name' => 'Source leaf']);
        $targetCategory = \App\Models\Category::create(['finance_scope_id' => $organization->id, 'name' => 'Target category', 'type' => 'expense']);
        $target = \App\Models\SubCategory::create(['finance_scope_id' => $organization->id, 'category_id' => $targetCategory->id, 'name' => 'Target leaf']);
        $role = \App\Models\Role::create(['finance_scope_id' => $project->id, 'name' => 'mapping-preview-project-role', 'guard_name' => 'web']);
        $role->givePermissionTo('reports.categories.view');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($owner, $project, $role->id);
        $grant = \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $source->id]);
        \App\Models\FinanceCategoryMapping::create(['target_scope_id' => $organization->id, 'source_sub_category_id' => $source->id,
            'target_sub_category_id' => $target->id, 'mapping_type' => 'default', 'allocation_percent' => 100,
            'priority' => 0, 'created_by_user_id' => $owner->id, 'effective_from' => '2026-12-01']);
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $preview = $registry->create($organization, $owner, 'America/Los_Angeles');
        config(['database.connections.mysql_org_source_second' => $config]);
        $result = null;
        DB::transaction(function () use ($grant, $registry, $preview, $owner, &$result): void {
            DB::table('role_category_permissions')->where('id', $grant->id)->first();
            DB::connection('mysql_org_source_second')->table('role_category_permissions')->where('id', $grant->id)->delete();
            $result = $registry->read($preview['preview_id'], $owner);
        });
        $this->assertSame($preview['preview_id'], $result['preview_id']);
        $this->assertArrayNotHasKey('finance_category_mappings', $result['counts']);
        $this->assertFalse(collect($result['changes'])->contains(fn (array $row): bool => $row['entity_type'] === 'finance_category_mapping'));
    }

    public function test_project_timezone_preview_rechecks_revoked_category_grant_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Scoped preview', 'code' => 'SCOPED-PREVIEW-MYSQL']);
        $scope = $project->financeScope;
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $owner->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id,
            'name' => 'scoped-preview-mysql', 'guard_name' => 'web']);
        $role->givePermissionTo(['projects.update', 'budgets.view']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($owner, $scope, $role->id);
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'name' => 'Private category', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id,
            'category_id' => $category->id, 'name' => 'Private leaf']);
        $grant = \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
        \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'created_by_user_id' => $owner->id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-12-01', 'amount' => '100']);
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $preview = $registry->create($scope, $owner, 'America/Los_Angeles');
        config(['database.connections.mysql_category_second' => $config]);
        $denied = false;
        DB::transaction(function () use ($grant, $registry, $preview, $owner, &$denied): void {
            DB::table('role_category_permissions')->where('id', $grant->id)->first();
            DB::connection('mysql_category_second')->table('role_category_permissions')->where('id', $grant->id)->delete();
            try {
                $registry->read($preview['preview_id'], $owner);
            } catch (\Illuminate\Auth\Access\AuthorizationException|\Illuminate\Validation\ValidationException|\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                $denied = true;
            }
        });
        $this->assertTrue($denied);
    }

    public function test_project_timezone_preview_rechecks_revoked_permission_outside_old_mysql_snapshot(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Private preview', 'code' => 'PRIVATE-PREVIEW-MYSQL']);
        $scope = $project->financeScope;
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $owner->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id,
            'name' => 'private-preview-mysql', 'guard_name' => 'web']);
        $role->givePermissionTo('projects.update');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($owner, $scope, $role->id);
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $preview = $registry->create($scope, $owner, 'America/Los_Angeles');
        $permissionId = DB::table('permissions')->where('name', 'projects.update')->value('id');
        config(['database.connections.mysql_permission_second' => $config]);
        $denied = false;
        $createDenied = false;
        $confirmDenied = false;
        $runKey = (string) \Illuminate\Support\Str::uuid();
        DB::transaction(function () use ($role, $permissionId, $registry, $preview, $owner, $scope, $runKey, &$denied, &$createDenied, &$confirmDenied): void {
            DB::table('role_has_permissions')->where('role_id', $role->id)->get(); // Establish the old snapshot.
            DB::connection('mysql_permission_second')->table('role_has_permissions')
                ->where('role_id', $role->id)->where('permission_id', $permissionId)->delete();
            try {
                $registry->read($preview['preview_id'], $owner);
            } catch (\Illuminate\Auth\Access\AuthorizationException|\Illuminate\Validation\ValidationException|\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                $denied = true;
            }
            try {
                $registry->create($scope, $owner, 'America/Los_Angeles');
            } catch (\Illuminate\Auth\Access\AuthorizationException|\Illuminate\Validation\ValidationException|\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                $createDenied = true;
            }
            try {
                app(\App\Services\Scopes\TimezoneChangeApplyProject::class)->confirm($preview['preview_id'], $owner, $runKey);
            } catch (\Illuminate\Auth\Access\AuthorizationException|\Illuminate\Validation\ValidationException|\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                $confirmDenied = true;
            }
        });
        $this->assertTrue($denied);
        $this->assertTrue($createDenied);
        $this->assertTrue($confirmDenied);
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $runKey]);
    }

    public function test_project_creation_waits_for_organization_fence_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $actor = User::factory()->create(['status' => 'active']);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $organization->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $actor->id, 'status' => 'active']);
        $systemRole = \App\Models\Role::create(['name' => 'create-project-system', 'guard_name' => 'web']);
        $systemRole->givePermissionTo('projects.create');
        $actor->assignRole($systemRole);
        $role = \App\Models\Role::create(['finance_scope_id' => $organization->id, 'name' => 'create-project-org', 'guard_name' => 'web']);
        $role->givePermissionTo('projects.create');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($actor, $organization, $role->id);
        $payload = ['organization_id' => $organization->id, 'name' => 'Fence project', 'code' => 'FENCE-PROJECT',
            'status' => 'active', 'starts_at' => '2026-12-01', 'ends_at' => '2026-12-31'];
        config(['database.connections.mysql_project_create_second' => $config]);
        DB::connection('mysql_project_create_second')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = false;
        $this->withoutExceptionHandling();
        app(ScopeWriteFence::class)->run([(int) $organization->id], function () use ($actor, $payload, &$blocked): void {
            DB::setDefaultConnection('mysql_project_create_second');
            try {
                $this->actingAs($actor)->post('/projects', $payload);
            } catch (\Throwable $exception) {
                $query = $exception;
                while ($query && ! $query instanceof QueryException) $query = $query->getPrevious();
                if (! $query instanceof QueryException || (int) ($query->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $this->assertTrue($blocked);
        $this->assertDatabaseMissing('projects', ['code' => 'FENCE-PROJECT']);
        $revision = (int) $organization->fresh()->data_revision;
        $this->actingAs($actor)->post('/projects', $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('projects', ['code' => 'FENCE-PROJECT']);
        $this->assertGreaterThan($revision, (int) $organization->fresh()->data_revision);
    }

    public function test_personal_timezone_and_linked_team_writer_serialize_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $owner = User::factory()->create(['status' => 'active']);
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $personal->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $team = \App\Models\FinanceScope::create(['type' => 'team', 'owner_user_id' => User::factory()->create()->id,
            'name' => 'Linked writer', 'code' => 'LINKED-WRITER', 'status' => 'active', 'business_timezone' => 'America/Los_Angeles']);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $owner->id, 'status' => 'active']);
        $account = \App\Models\Account::create(['finance_scope_id' => $personal->id, 'created_by_user_id' => $owner->id, 'name' => 'Linked wallet', 'currency' => 'VND']);
        $category = \App\Models\Category::create(['finance_scope_id' => $personal->id, 'name' => 'Linked expense', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $personal->id, 'category_id' => $category->id, 'name' => 'Linked leaf']);
        $transaction = \App\Models\Transaction::create(['finance_scope_id' => $personal->id, 'created_by_user_id' => $owner->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Linked transaction', 'amount' => '100', 'transaction_date' => '2026-12-17']);
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $service = app(\App\Services\Scopes\TimezoneChangeApplyPersonal::class);
        $preview = $registry->create($personal, $owner, 'America/Los_Angeles');
        $key = (string) \Illuminate\Support\Str::uuid();
        config(['database.connections.mysql_linked_second' => $config]);
        DB::connection('mysql_linked_second')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $confirmBlocked = false;
        app(ScopeWriteFence::class)->run([(int) $team->id], function () use ($service, $preview, $owner, $key, &$confirmBlocked): void {
            DB::setDefaultConnection('mysql_linked_second');
            try {
                $service->confirm($preview['preview_id'], $owner, $key);
            } catch (\Throwable $exception) {
                $query = $exception;
                while ($query && ! $query instanceof QueryException) $query = $query->getPrevious();
                if (! $query instanceof QueryException || (int) ($query->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $confirmBlocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $this->assertTrue($confirmBlocked);
        try {
            $service->confirm($preview['preview_id'], $owner, $key);
            $this->fail('A committed linked Team write must invalidate the preview.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
            $this->assertTrue(true);
        }
        $fresh = $registry->create($personal->fresh(), $owner, 'America/Los_Angeles');
        $teamBlocked = false;
        $injected = false;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use ($team, &$teamBlocked, &$injected): void {
            if ($injected || ! str_contains(strtolower($event->sql), 'update `transactions` set `transaction_date`')) return;
            $injected = true;
            DB::setDefaultConnection('mysql_linked_second');
            try {
                app(ScopeWriteFence::class)->run([(int) $team->id], fn () => DB::table('finance_scopes')->where('id', $team->id)->update(['name' => 'Team concurrent write']));
            } catch (\Throwable $exception) {
                $query = $exception;
                while ($query && ! $query instanceof QueryException) $query = $query->getPrevious();
                if (! $query instanceof QueryException || (int) ($query->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $teamBlocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $result = $service->confirm($fresh['preview_id'], $owner, (string) \Illuminate\Support\Str::uuid());
        $this->assertTrue($injected);
        $this->assertTrue($teamBlocked);
        $this->assertSame('published', $result['status']);
        $this->assertSame('2026-12-16', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('Linked writer', $team->fresh()->name);
    }

    public function test_personal_preview_detects_new_team_membership_outside_old_mysql_snapshot(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $member = User::factory()->create(['status' => 'active']);
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $team = app(\App\Services\Teams\TeamScopeService::class)->createTeam(User::factory()->create(['status' => 'active']), ['name' => 'New preview team']);
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $preview = $registry->create($personal, $member, 'America/Los_Angeles');
        config(['database.connections.mysql_membership_second' => $config]);
        $stale = false;
        $createBlocked = false;
        DB::transaction(function () use ($team, $member, $personal, $preview, $registry, &$stale, &$createBlocked): void {
            DB::table('finance_scopes')->where('id', $personal->id)->first(); // Establish a consistent snapshot before the join.
            DB::setDefaultConnection('mysql_membership_second');
            try {
                app(\App\Services\Teams\TeamScopeService::class)->addAcceptedMember($team, $member);
            } finally {
                DB::setDefaultConnection('mysql');
            }
            try {
                $registry->read($preview['preview_id'], $member);
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                $stale = true;
            }
            try {
                $registry->create($personal, $member, 'America/Los_Angeles');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                $createBlocked = true;
            }
        });
        $this->assertTrue($stale);
        $this->assertTrue($createBlocked);
        $this->assertSame('Asia/Ho_Chi_Minh', $personal->fresh()->business_timezone);
    }

    public function test_team_join_waits_for_personal_owner_lock_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $service = app(\App\Services\Teams\TeamScopeService::class);
        $team = $service->createTeam($owner, ['name' => 'Concurrent membership']);
        $service->addAcceptedMember($team, $member);
        DB::table('finance_scope_members')->where('finance_scope_id', $team->id)->where('user_id', $member->id)->update(['status' => 'removed']);
        config(['database.connections.mysql_join_second' => $config]);
        DB::connection('mysql_join_second')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = false;
        DB::transaction(function () use ($member, $service, $team, &$blocked): void {
            DB::table('users')->where('id', $member->id)->lockForUpdate()->first();
            DB::setDefaultConnection('mysql_join_second');
            try {
                $service->addAcceptedMember($team, $member);
            } catch (\Throwable $exception) {
                $query = $exception;
                while ($query && ! $query instanceof QueryException) $query = $query->getPrevious();
                if (! $query instanceof QueryException || (int) ($query->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $this->assertTrue($blocked);
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $member->id, 'status' => 'removed']);
        $service->addAcceptedMember($team, $member);
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $team->id, 'user_id' => $member->id, 'status' => 'active']);
    }

    public function test_personal_timezone_budget_failure_rolls_back_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $account = \App\Models\Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Budget rollback wallet', 'currency' => 'VND']);
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Budget rollback category', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Budget rollback leaf']);
        $transaction = \App\Models\Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Budget rollback transaction', 'amount' => '100', 'transaction_date' => '2026-12-17']);
        $budget = \App\Models\Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-12-01', 'amount' => '100']);
        $preview = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class)->create($scope, $owner, 'America/Los_Angeles');
        $key = (string) \Illuminate\Support\Str::uuid();
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event): void {
            if (str_contains(strtolower($event->sql), 'update `budgets` set `period_start`')) {
                throw new \RuntimeException('Injected fault after budget date update.');
            }
        });
        try {
            app(\App\Services\Scopes\TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $owner, $key);
            $this->fail('A budget failure must roll back the complete transaction.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Injected fault', $exception->getMessage());
        }
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-12-01', $budget->fresh()->period_start->toDateString());
        $this->assertSame('2026-12-01', DB::table('budgets')->where('id', $budget->id)->value('period_month'));
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
        $this->assertDatabaseCount('migration_items', 0);
    }

    public function test_personal_budget_month_check_waits_for_concurrent_writer_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'America/Los_Angeles']);
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Budget month', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Budget month leaf']);
        $payload = ['sub_category_id' => $leaf->id, 'period_start' => '2026-11-01', 'amount' => '600', 'currency_snapshot' => 'VND'];
        config(['database.connections.mysql_budget_second' => $config]);
        DB::connection('mysql_budget_second')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = false;
        $this->withoutExceptionHandling();
        DB::transaction(function () use ($scope, $owner, $leaf, $payload, &$blocked): void {
            $anchor = \App\Services\Scopes\LocalDateAnchor::fromDate('2026-12-01', 'Asia/Ho_Chi_Minh');
            \App\Models\Budget::createWithDateAnchor('period_start', $anchor, ['finance_scope_id' => $scope->id,
                'created_by_user_id' => $owner->id, 'sub_category_id' => $leaf->id, 'period_start' => '2026-11-30', 'amount' => '500']);
            DB::setDefaultConnection('mysql_budget_second');
            try {
                $this->actingAs($owner)->post('/personal/finance/budgets', $payload);
            } catch (\Throwable $exception) {
                $query = $exception;
                while ($query && ! $query instanceof QueryException) $query = $query->getPrevious();
                if (! $query instanceof QueryException || (int) ($query->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $this->assertTrue($blocked);
        $this->actingAs($owner)->post('/personal/finance/budgets', $payload)->assertSessionHasNoErrors();
        $budgets = \App\Models\Budget::where('finance_scope_id', $scope->id)->where('sub_category_id', $leaf->id)->get();
        $this->assertCount(1, $budgets);
        $this->assertSame('2026-11-30', $budgets->first()->period_start->toDateString());
        $this->assertSame('600.000', $budgets->first()->amount);
    }

    public function test_internal_personal_timezone_apply_rolls_back_mid_write_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $account = \App\Models\Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Rollback wallet', 'currency' => 'VND']);
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Rollback category', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Rollback leaf']);
        $transaction = \App\Models\Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Rollback transaction', 'amount' => '100', 'transaction_date' => '2026-12-17']);
        $preview = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class)->create($scope, $owner, 'America/Los_Angeles');
        $key = (string) \Illuminate\Support\Str::uuid();
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event): void {
            if (str_contains(strtolower($event->sql), 'update `transactions` set `transaction_date`')) {
                throw new \RuntimeException('Injected fault after transaction date update.');
            }
        });
        try {
            app(\App\Services\Scopes\TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $owner, $key);
            $this->fail('Injected failure must roll back the conversion.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Injected fault', $exception->getMessage());
        }
        $this->assertSame('2026-12-17', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertSame(0, (int) $scope->fresh()->settings_version);
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
        $this->assertDatabaseCount('migration_items', 0);
    }

    public function test_timezone_preview_detects_new_revision_outside_old_mysql_snapshot(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $preview = $registry->create($scope, $owner, 'America/Los_Angeles');
        config(['database.connections.mysql_preview_second' => $config]);
        $stale = false;
        $newPreviewBlocked = false;
        DB::transaction(function () use ($scope, $registry, $preview, $owner, &$stale, &$newPreviewBlocked): void {
            DB::table('finance_scopes')->where('id', $scope->id)->first();
            DB::connection('mysql_preview_second')->table('finance_scopes')->where('id', $scope->id)->increment('data_revision');
            try {
                $registry->read($preview['preview_id'], $owner);
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                $stale = true;
            }
            try {
                $registry->create($scope, $owner, 'America/Los_Angeles');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                $newPreviewBlocked = true;
            }
        });
        $this->assertTrue($stale);
        $this->assertTrue($newPreviewBlocked);
    }

    public function test_personal_timezone_apply_rechecks_scope_owner_with_current_locking_read_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $preview = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class)->create($scope, $owner, 'America/Los_Angeles');
        $key = (string) \Illuminate\Support\Str::uuid();
        config(['database.connections.mysql_owner_second' => $config]);
        $denied = false;
        $previewDenied = false;
        DB::transaction(function () use ($scope, $owner, $other, $preview, $key, &$denied, &$previewDenied): void {
            DB::table('finance_scopes')->where('id', $scope->id)->first(); // Establish the original consistent snapshot.
            DB::connection('mysql_owner_second')->table('finance_scopes')->where('id', $scope->id)
                ->update(['owner_user_id' => $other->id]);
            try {
                app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class)->read($preview['preview_id'], $owner);
            } catch (\Illuminate\Auth\Access\AuthorizationException) {
                $previewDenied = true;
            }
            try {
                app(\App\Services\Scopes\TimezoneChangeApplyPersonal::class)->confirm($preview['preview_id'], $owner, $key);
            } catch (\Illuminate\Auth\Access\AuthorizationException) {
                $denied = true;
            }
        });
        $this->assertTrue($previewDenied);
        $this->assertTrue($denied);
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
    }

    public function test_personal_timezone_apply_rechecks_actor_before_publish_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $preview = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class)->create($scope, $owner, 'America/Los_Angeles');
        $service = app(\App\Services\Scopes\TimezoneChangeApplyPersonal::class);
        $key = (string) \Illuminate\Support\Str::uuid();
        config(['database.connections.mysql_actor_second' => $config]);
        DB::connection('mysql_actor_second')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = false;
        DB::transaction(function () use ($owner, $service, $preview, $key, &$blocked): void {
            DB::table('users')->where('id', $owner->id)->update(['status' => 'inactive']);
            DB::setDefaultConnection('mysql_actor_second');
            try {
                $service->confirm($preview['preview_id'], $owner, $key);
            } catch (\Throwable $exception) {
                $query = $exception;
                while ($query && ! $query instanceof QueryException) $query = $query->getPrevious();
                if (! $query instanceof QueryException || (int) ($query->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $this->assertTrue($blocked);
        try {
            $service->confirm($preview['preview_id'], $owner, $key);
            $this->fail('An inactive actor must not publish a timezone change.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertTrue(true);
        }
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
    }

    public function test_internal_personal_timezone_apply_and_writer_invalidation_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $account = \App\Models\Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'MySQL wallet', 'currency' => 'VND']);
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'MySQL category', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'MySQL leaf']);
        $transaction = \App\Models\Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'MySQL timezone', 'amount' => '100', 'transaction_date' => '2026-12-17']);
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $service = app(\App\Services\Scopes\TimezoneChangeApplyPersonal::class);
        $preview = $registry->create($scope, $owner, 'America/Los_Angeles');
        $key = (string) \Illuminate\Support\Str::uuid();
        $result = $service->confirm($preview['preview_id'], $owner, $key);
        $this->assertSame('published', $result['status']);
        $this->assertSame('2026-12-16', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame($result, $service->confirm($preview['preview_id'], $owner, $key));

        $back = $registry->create($scope->fresh(), $owner, 'Asia/Ho_Chi_Minh');
        $nextKey = (string) \Illuminate\Support\Str::uuid();
        config(['database.connections.mysql_timezone_second' => $config]);
        DB::connection('mysql_timezone_second')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = false;
        app(ScopeWriteFence::class)->run([(int) $scope->id], function () use ($scope, $owner, $service, $back, $nextKey, &$blocked): void {
            DB::table('finance_scopes')->where('id', $scope->id)->update(['name' => 'Changed by writer']);
            DB::setDefaultConnection('mysql_timezone_second');
            try {
                $service->confirm($back['preview_id'], $owner, $nextKey);
            } catch (\Throwable $exception) {
                $query = $exception instanceof QueryException ? $exception : $exception->getPrevious();
                if (! $query instanceof QueryException || (int) ($query->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $this->assertTrue($blocked);
        try {
            $service->confirm($back['preview_id'], $owner, $nextKey);
            $this->fail('The committed writer must invalidate the preview.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('America/Los_Angeles', $scope->fresh()->business_timezone);
        $this->assertSame('2026-12-16', $transaction->fresh()->transaction_date->toDateString());
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $nextKey]);
    }

    public function test_timezone_preview_registry_round_trips_versions_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $registry = app(\App\Services\Scopes\TimezoneChangePreviewRegistry::class);
        $preview = $registry->create($scope, $owner, 'America/Los_Angeles');
        $this->assertSame($preview['preview_id'], $registry->read($preview['preview_id'], $owner)['preview_id']);
        DB::table('finance_scopes')->where('id', $scope->id)->increment('data_revision');
        try {
            $registry->read($preview['preview_id'], $owner);
            $this->fail('A stale preview must not be read as current.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    public function test_project_import_waits_for_parent_lock_and_rechecks_settings_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $runDir = base_path('.local-work/runs/phpunit/p02c-import/'
            .now()->setTimezone('Asia/Ho_Chi_Minh')->format('Ymd-His').'-test-'.\Illuminate\Support\Str::uuid());
        config(['filesystems.disks.local.root' => $runDir.'/private']);
        app('filesystem')->forgetDisk('local');
        foreach (['transactions.import', 'transactions.create'] as $permission) {
            \Spatie\Permission\Models\Permission::findOrCreate($permission, 'web');
        }
        $actor = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $actor->id, 'name' => 'Import fence', 'code' => 'IMPORT-FENCE']);
        $scope = $project->financeScope;
        $role = \App\Models\Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id,
            'name' => 'mysql-import-fence', 'guard_name' => 'web']);
        $role->givePermissionTo(['transactions.import', 'transactions.create']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($actor, $scope, $role->id);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active']);
        $account = \App\Models\Account::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id,
            'created_by_user_id' => $actor->id, 'name' => 'Import account', 'currency' => 'VND', 'is_active' => true]);
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id,
            'name' => 'Import category', 'type' => 'expense', 'is_active' => true]);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id,
            'category_id' => $category->id, 'name' => 'Import leaf', 'is_active' => true]);
        \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
        $csv = "account_id,sub_category_id,type,name,amount,transaction_date,due_date,reference,description\n"
            .$account->id.','.$leaf->id.",expense,MySQL import fence,100,2026-12-17,,,\n";
        $preview = app(\App\Services\Import\PreviewImport::class);
        $commit = app(\App\Services\Import\CommitImport::class);
        $batch = $preview->handle($actor, $project, $csv, 'import.csv');
        $this->assertSame('ready', $batch->status);
        config(['database.connections.mysql_import_second' => $config]);
        DB::connection('mysql_import_second')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = false;
        app(ScopeWriteFence::class)->run([(int) $scope->parent_scope_id], function () use ($commit, $actor, $project, $batch, &$blocked): void {
            DB::setDefaultConnection('mysql_import_second');
            try {
                $commit->handle($actor, $project, $batch->id, $batch->file_digest);
            } catch (\Throwable $exception) {
                $queryException = $exception instanceof QueryException ? $exception : $exception->getPrevious();
                if (! $queryException instanceof QueryException || (int) ($queryException->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
            DB::setDefaultConnection('mysql_import_second');
            try {
                $this->actingAs($actor)->postJson('/projects/'.$project->code.'/transactions/import/'.$batch->id.'/commit',
                    ['digest' => $batch->file_digest])->assertStatus(409)->assertJsonPath('message', __('lang.scope_change_retry'));
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $this->assertTrue($blocked);
        $this->assertSame('ready', $batch->fresh()->status);
        $this->assertSame('committed', $commit->handle($actor, $project, $batch->id, $batch->file_digest)->status);
        $this->assertSame('committed', $commit->handle($actor, $project, $batch->id, $batch->file_digest)->status);
        $stale = $preview->handle($actor, $project, $csv, 'second.csv');
        DB::table('finance_scopes')->where('id', $scope->parent_scope_id)->increment('settings_version');
        try {
            $commit->handle($actor, $project, $stale->id, $stale->file_digest);
            $this->fail('An import preview must be refreshed after the parent settings change.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('batch', $exception->errors());
        }
        $this->assertSame('ready', $stale->fresh()->status);
    }

    public function test_team_invitation_decline_waits_for_scope_lock_and_retries_after_commit(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        \Illuminate\Support\Facades\Mail::fake();
        $owner = User::factory()->create();
        $team = app(\App\Services\Teams\TeamScopeService::class)->createTeam($owner, ['name' => 'MySQL invitation fence']);
        $invitee = User::factory()->create(['status' => 'active', 'email_verified_at' => now()]);
        $service = app(\App\Services\Teams\TeamInvitationService::class);
        $invitation = $service->invite($team, $invitee->email, $owner);
        $token = $invitation->plainToken;
        config(['database.connections.mysql_invitation_second' => $config]);
        DB::connection('mysql_invitation_second')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = false;
        app(ScopeWriteFence::class)->run([(int) $team->id], function () use ($service, $token, $invitee, &$blocked): void {
            DB::setDefaultConnection('mysql_invitation_second');
            try {
                $service->decline($token, $invitee);
            } catch (QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $this->assertTrue($blocked);
        $this->assertSame('pending', $invitation->fresh()->status);
        $service->decline($token, $invitee);
        $this->assertSame('declined', $invitation->fresh()->status);
    }

    public function test_mapping_writer_waits_for_project_fence_and_can_retry_after_commit(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $actor = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $actor->id, 'name' => 'Fence project', 'code' => 'FENCE-PROJECT']);
        $organization = $project->financeScope->parent;
        $sourceCategory = \App\Models\Category::create(['finance_scope_id' => $project->finance_scope_id, 'name' => 'Source', 'type' => 'expense', 'is_active' => true]);
        $source = \App\Models\SubCategory::create(['finance_scope_id' => $project->finance_scope_id, 'category_id' => $sourceCategory->id, 'name' => 'Source leaf', 'is_active' => true]);
        $targetCategory = \App\Models\Category::create(['finance_scope_id' => $organization->id, 'name' => 'Target', 'type' => 'expense', 'is_active' => true]);
        $target = \App\Models\SubCategory::create(['finance_scope_id' => $organization->id, 'category_id' => $targetCategory->id, 'name' => 'Target leaf', 'is_active' => true]);
        config(['database.connections.mysql_mapping_second' => $config]);
        $second = DB::connection('mysql_mapping_second');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $mappingService = app(\App\Services\Reports\CategoryMappingService::class);
        $blocked = false;
        app(ScopeWriteFence::class)->run([(int) $project->finance_scope_id], function () use ($mappingService, $source, $organization, $target, $actor, &$blocked): void {
            DB::setDefaultConnection('mysql_mapping_second');
            try {
                $mappingService->createMapping($source, $organization, $target, $actor);
            } catch (QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            } finally {
                DB::setDefaultConnection('mysql');
            }
        });
        $this->assertTrue($blocked);
        $this->assertSame(0, DB::table('finance_category_mappings')->count());
        $mapping = $mappingService->createMapping($source, $organization, $target, $actor);
        $this->assertSame((int) $source->id, (int) $mapping->source_sub_category_id);
        $this->assertSame(1, DB::table('finance_category_mappings')->count());
    }

    public function test_linked_scopes_block_a_competing_writer_while_an_independent_scope_can_write(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $service = app(PersonalFinanceScopeService::class);
        $first = $service->getOrCreateForUser(User::factory()->create());
        $secondScope = $service->getOrCreateForUser(User::factory()->create());
        $independent = $service->getOrCreateForUser(User::factory()->create());
        config(['database.connections.mysql_linked_second' => $config]);
        $other = DB::connection('mysql_linked_second');
        $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $fence = app(ScopeWriteFence::class);
        $blocked = false;
        $fence->run([(int) $secondScope->id, (int) $first->id], function () use ($fence, $secondScope, $independent, $other, &$blocked): void {
            try {
                $fence->run([(int) $secondScope->id], fn () => null, $other);
            } catch (QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            }
            $fence->run([(int) $independent->id], fn () => null, $other);
        });
        $this->assertTrue($blocked);
        $this->assertSame(1, (int) $first->fresh()->data_revision);
        $this->assertSame(1, (int) $secondScope->fresh()->data_revision);
        $this->assertSame(1, (int) $independent->fresh()->data_revision);
        $fence->run([(int) $secondScope->id], fn () => null, $other);
        $this->assertSame(2, (int) $secondScope->fresh()->data_revision);
    }

    public function test_second_writer_waits_for_scope_lock_and_can_retry_after_commit(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser(User::factory()->create());
        config(['database.connections.mysql_fence_second' => $config]);
        $second = DB::connection('mysql_fence_second');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = false;
        $fence = app(ScopeWriteFence::class);
        $fence->run([$scope->id], function () use ($fence, $scope, $second, &$blocked): void {
            try {
                $fence->run([$scope->id], fn () => null, $second);
            } catch (QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            }
        });
        $this->assertTrue($blocked);
        $this->assertSame(1, (int) $scope->fresh()->data_revision);
        $fence->run([$scope->id], fn () => null, $second);
        $this->assertSame(2, (int) $scope->fresh()->data_revision);
    }
}
