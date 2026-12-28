<?php

namespace Tests\Feature\Reports;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use App\Services\Reports\RollUpReportService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ProjectFixture;
use Tests\TestCase;

class OrganizationRollUpConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the isolated finmanage_p01_test MySQL database.');
        }

        parent::setUp();
        $connection = config('database.connections.mysql');
        if (($connection['host'] ?? null) !== '127.0.0.1'
            || (string) ($connection['port'] ?? '') !== '3306'
            || ($connection['database'] ?? null) !== 'finmanage_p01_test'
            || ! empty($connection['unix_socket'])
            || ! empty($connection['url'])) {
            throw new \RuntimeException('Refusing to reset a database outside the approved local test target.');
        }
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->getDatabaseName());
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
    }

    #[DataProvider('organizationRevocations')]
    public function test_org_revocation_waits_for_rollup_response(string $kind): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $actor = User::factory()->create();
        $project = ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Review project', 'code' => 'REVIEW-ORG-LOCK']);
        $organization = $project->financeScope->parent;
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'review-org-lock', 'guard_name' => 'web']);
        $role->givePermissionTo('reports.rollup.view');
        FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $actor->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($actor, $organization, $role->id);
        $category = Category::create(['name' => 'Private category', 'type' => 'expense', 'finance_scope_id' => $organization->id]);
        $leaf = SubCategory::create(['name' => 'Private leaf', 'category_id' => $category->id, 'finance_scope_id' => $organization->id]);
        $account = Account::create(['name' => 'Org account', 'currency' => 'VND', 'created_by_user_id' => $owner->id, 'finance_scope_id' => $organization->id]);
        Transaction::recordForCurrency('VND', ['name' => 'Private expense', 'amount' => '777', 'type' => 'expense', 'status' => 'settled',
            'transaction_date' => '2026-12-01', 'created_by_user_id' => $owner->id, 'finance_scope_id' => $organization->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id]);
        config(['database.connections.mysql_p01_second' => config('database.connections.mysql')]);
        $second = DB::connection('mysql_p01_second');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $attempted = false;
        $locked = false;
        DB::listen(function (QueryExecuted $query) use ($organization, $actor, $second, $kind, $role, &$attempted, &$locked): void {
            if ($attempted || $query->connectionName !== 'mysql' || DB::transactionLevel() === 0
                || ! str_contains(strtolower($query->sql), 'from `finance_scopes`')) return;
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 50) as $frame) {
                if (($frame['class'] ?? '') !== RollUpReportService::class) continue;
                $attempted = true;
                try {
                    if ($kind === 'membership') {
                        $second->table('finance_scope_members')->where('finance_scope_id', $organization->id)
                            ->where('user_id', $actor->id)->update(['status' => 'inactive']);
                    } else {
                        $permissionId = $second->table('permissions')->where('name', 'reports.rollup.view')->value('id');
                        $second->table('role_has_permissions')->where('role_id', $role->id)->where('permission_id', $permissionId)->delete();
                    }
                } catch (\Illuminate\Database\QueryException $exception) {
                    if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                    $locked = true;
                }
                break;
            }
        });
        $request = \Illuminate\Http\Request::create('/organizations/'.$organization->code.'/roll-up-report');
        $route = new \Illuminate\Routing\Route('GET', '/organizations/{organization}/roll-up-report', []);
        $route->bind($request);
        $route->setParameter('organization', $organization);
        $request->setRouteResolver(fn () => $route);
        $request->setUserResolver(fn () => $actor);
        app(\App\Http\Controllers\Organizations\RollUpReportController::class)->index($request);
        $this->assertTrue($attempted);
        $this->assertTrue($locked, 'Org access must remain locked until report response is assembled.');
        if ($kind === 'membership') {
            $this->assertSame(1, $second->table('finance_scope_members')->where('finance_scope_id', $organization->id)
                ->where('user_id', $actor->id)->update(['status' => 'inactive']));
        } else {
            $permissionId = $second->table('permissions')->where('name', 'reports.rollup.view')->value('id');
            $this->assertSame(1, $second->table('role_has_permissions')->where('role_id', $role->id)->where('permission_id', $permissionId)->delete());
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        }
        try {
            app(\App\Http\Controllers\Organizations\RollUpReportController::class)->index($request);
            $this->fail('A later report must reject the revoked member.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public static function organizationRevocations(): array
    {
        return ['membership' => ['membership'], 'report permission' => ['permission']];
    }

    public static function revocationCases(): array
    {
        return [
            'membership' => ['membership'],
            'category grant' => ['category'],
            'report permission' => ['report_permission'],
            'detail permission' => ['detail_permission'],
            'membership with legacy null project id' => ['legacy_membership'],
            'category revoked during final transaction' => ['category_snapshot'],
            'category revocation waits while project CSV is generated' => ['export_category'],
            'membership revocation waits while project CSV is generated' => ['export_membership'],
            'export permission revocation waits while project CSV is generated' => ['export_permission'],
            'project grant revocation waits while organization CSV is generated' => ['report_export_category'],
            'organization category revoked after CSV snapshot' => ['organization_category_snapshot'],
            'organization category hierarchy changes after CSV snapshot' => ['organization_hierarchy_snapshot'],
            'project category hierarchy changes after report snapshot' => ['hierarchy_snapshot'],
            'transaction date changes during report' => ['transaction_date_update'],
            'organization timezone changes during report' => ['org_timezone_update'],
            'project conversion begins during report' => ['project_change_begins'],
            'project access revoked while conversion is active' => ['project_change_revoked'],
        ];
    }

    #[DataProvider('revocationCases')]
    public function test_revoked_access_during_report_is_not_returned(string $revocation): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $actor = User::factory()->create();
        $project = ProjectFixture::create([
            'created_by_user_id' => $owner->id,
            'name' => 'Concurrency project',
            'code' => 'CONCURRENCY-P01',
        ]);
        $scope = $project->financeScope;
        $organization = $scope->parent;
        $orgRole = Role::create([
            'finance_scope_id' => $organization->id,
            'name' => 'concurrency-org-reader',
            'slug' => 'concurrency-org-reader',
            'guard_name' => 'web',
        ]);
        $orgRole->givePermissionTo(in_array($revocation, ['organization_category_snapshot', 'organization_hierarchy_snapshot'], true)
            ? ['reports.categories.view', 'reports.export']
            : ['reports.rollup.view', 'reports.categories.view', 'reports.export']);
        FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $actor->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($actor, $organization, $orgRole->id);

        $orgTransactionLeaf = null;
        $orgOtherLeaf = null;
        if (in_array($revocation, ['organization_category_snapshot', 'organization_hierarchy_snapshot'], true)) {
            $orgCategory = Category::create(['name' => 'Org category', 'type' => 'expense', 'finance_scope_id' => $organization->id]);
            $orgLeaf = SubCategory::create(['name' => 'Org leaf', 'category_id' => $orgCategory->id, 'finance_scope_id' => $organization->id]);
            $orgLeaf->update(['path' => "/{$orgLeaf->id}/"]);
            $orgTransactionLeaf = $orgLeaf;
            if ($revocation === 'organization_hierarchy_snapshot') {
                $orgOtherLeaf = SubCategory::create(['name' => 'Other org leaf', 'category_id' => $orgCategory->id, 'finance_scope_id' => $organization->id]);
                $orgOtherLeaf->update(['path' => "/{$orgOtherLeaf->id}/"]);
                $orgTransactionLeaf = SubCategory::create(['name' => 'Org descendant', 'category_id' => $orgCategory->id,
                    'finance_scope_id' => $organization->id, 'parent_id' => $orgLeaf->id]);
                $orgTransactionLeaf->update(['path' => "/{$orgLeaf->id}/{$orgTransactionLeaf->id}/"]);
            }
            app(RolePermissionService::class)->syncCategoryScope($orgRole, [['type' => 'sub_category', 'id' => $orgLeaf->id]]);
            $orgAccount = Account::create(['name' => 'Org account', 'currency' => 'VND',
                'created_by_user_id' => $owner->id, 'finance_scope_id' => $organization->id]);
            Transaction::recordForCurrency('VND', ['name' => 'Org private expense', 'amount' => '777',
                'type' => 'expense', 'status' => 'settled', 'transaction_date' => '2026-12-01',
                'created_by_user_id' => $owner->id, 'finance_scope_id' => $organization->id,
                'account_id' => $orgAccount->id, 'sub_category_id' => $orgTransactionLeaf->id]);
        }

        $projectRole = Role::create([
            'finance_scope_id' => $scope->id,
            'project_id' => $project->id,
            'name' => 'concurrency-project-reader',
            'slug' => 'concurrency-project-reader',
            'guard_name' => 'web',
        ]);
        $projectRole->givePermissionTo(['reports.categories.view', 'transactions.view', 'transactions.export']);
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($actor, $scope, $projectRole->id);

        $category = Category::create([
            'name' => 'Concurrency category', 'type' => 'expense',
            'finance_scope_id' => $scope->id, 'project_id' => $project->id,
        ]);
        $leaf = SubCategory::create([
            'name' => 'Concurrency leaf', 'category_id' => $category->id,
            'finance_scope_id' => $scope->id, 'project_id' => $project->id,
        ]);
        $leaf->update(['path' => "/{$leaf->id}/"]);
        $transactionLeaf = $leaf;
        $otherLeaf = null;
        if ($revocation === 'hierarchy_snapshot') {
            $otherLeaf = SubCategory::create(['name' => 'Other leaf', 'category_id' => $category->id,
                'finance_scope_id' => $scope->id, 'project_id' => $project->id]);
            $otherLeaf->update(['path' => "/{$otherLeaf->id}/"]);
            $transactionLeaf = SubCategory::create(['name' => 'Descendant', 'category_id' => $category->id,
                'finance_scope_id' => $scope->id, 'project_id' => $project->id, 'parent_id' => $leaf->id]);
            $transactionLeaf->update(['path' => "/{$leaf->id}/{$transactionLeaf->id}/"]);
        }
        app(RolePermissionService::class)->syncCategoryScope($projectRole, [
            ['type' => 'sub_category', 'id' => $leaf->id],
        ]);
        $account = Account::create([
            'name' => 'Concurrency account', 'currency' => 'VND',
            'created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id,
            'project_id' => $project->id,
        ]);
        $transaction = Transaction::recordForCurrency('VND', [
            'name' => 'Concurrency private expense', 'amount' => '300',
            'type' => 'expense', 'status' => 'settled', 'transaction_date' => '2026-12-01',
            'created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id,
            'project_id' => $project->id, 'account_id' => $account->id, 'sub_category_id' => $transactionLeaf->id,
        ]);
        if ($revocation === 'legacy_membership') {
            DB::table('transactions')->where('id', $transaction->id)->update(['project_id' => null]);
        }
        $runId = in_array($revocation, ['project_change_begins', 'project_change_revoked'], true)
            ? DB::table('migration_runs')->insertGetId(['run_key' => (string) \Illuminate\Support\Str::uuid(),
                'run_type' => 'timezone_change', 'status' => 'applying', 'rule_version' => 'timezone-1',
                'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]) : null;
        if ($revocation === 'project_change_revoked') {
            DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $runId]);
        }

        config(['database.connections.mysql_p01_second' => config('database.connections.mysql')]);
        if (str_starts_with($revocation, 'export_') || $revocation === 'report_export_category') {
            DB::connection('mysql_p01_second')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        }
        $revoked = false;
        $locked = false;
        DB::listen(function (QueryExecuted $query) use ($scope, $organization, $actor, $orgRole, $projectRole, $transaction, $transactionLeaf, $otherLeaf, $orgTransactionLeaf, $orgOtherLeaf, $revocation, $runId, &$revoked, &$locked): void {
            $sql = strtolower($query->sql);
            $atOrgSnapshot = in_array($revocation, ['organization_category_snapshot', 'organization_hierarchy_snapshot'], true)
                && DB::connection('mysql')->transactionLevel() > 0
                && str_starts_with($sql, 'select') && str_contains($sql, 'from `users`');
            $atProjectRead = in_array($revocation, ['category_snapshot', 'hierarchy_snapshot', 'project_change_revoked'], true)
                && DB::connection('mysql')->transactionLevel() > 0
                && str_starts_with($sql, 'select')
                && str_contains($sql, 'from `projects`');
            $atTransactionRead = ! in_array($revocation, ['category_snapshot', 'hierarchy_snapshot', 'project_change_revoked', 'organization_category_snapshot', 'organization_hierarchy_snapshot'], true)
                // Export, report snapshot, then final authorization lock are
                // three nested transactions. Probe only after the grants lock.
                && ($revocation !== 'report_export_category' || DB::connection('mysql')->transactionLevel() >= 3)
                && str_starts_with($sql, 'select')
                && str_contains($sql, 'from `transactions`')
                && in_array($scope->id, $query->bindings);
            if ($revoked || $query->connectionName !== 'mysql' || (! $atProjectRead && ! $atTransactionRead && ! $atOrgSnapshot)) {
                return;
            }

            $revoked = true;
            if ($revocation === 'project_change_revoked') {
                DB::connection('mysql_p01_second')->table('finance_scope_members')->where('finance_scope_id', $scope->id)
                    ->where('user_id', $actor->id)->update(['status' => 'inactive']);
            } elseif ($revocation === 'project_change_begins') {
                DB::connection('mysql_p01_second')->table('finance_scopes')->where('id', $scope->id)
                    ->update(['active_change_id' => $runId]);
            } elseif ($revocation === 'org_timezone_update') {
                DB::connection('mysql_p01_second')->table('finance_scopes')->where('id', $organization->id)
                    ->update(['business_timezone' => 'America/Los_Angeles']);
            } elseif ($revocation === 'transaction_date_update') {
                $second = DB::connection('mysql_p01_second');
                $second->transaction(function () use ($second, $transaction): void {
                    $second->table('transactions')->where('id', $transaction->id)->update(['transaction_date' => '2026-12-02']);
                    $second->table('scope_time_anchors')->where('entity_type', 'transaction')
                        ->where('entity_id', $transaction->id)->where('field_key', 'transaction_date')
                        ->update(['instant_utc' => '2026-12-01 17:00:00.000000', 'original_local_date' => '2026-12-02']);
                });
            } elseif ($revocation === 'hierarchy_snapshot') {
                DB::connection('mysql_p01_second')->table('sub_categories')->where('id', $transactionLeaf->id)
                    ->update(['parent_id' => $otherLeaf->id, 'path' => "/{$otherLeaf->id}/{$transactionLeaf->id}/"]);
            } elseif ($revocation === 'organization_hierarchy_snapshot') {
                DB::connection('mysql_p01_second')->table('sub_categories')->where('id', $orgTransactionLeaf->id)
                    ->update(['parent_id' => $orgOtherLeaf->id, 'path' => "/{$orgOtherLeaf->id}/{$orgTransactionLeaf->id}/"]);
            } elseif ($revocation === 'organization_category_snapshot') {
                DB::connection('mysql_p01_second')->table('role_category_permissions')->where('role_id', $orgRole->id)->delete();
            } elseif (in_array($revocation, ['membership', 'legacy_membership'], true)) {
                DB::connection('mysql_p01_second')->table('finance_scope_members')
                    ->where('finance_scope_id', $scope->id)
                    ->where('user_id', $actor->id)
                    ->update(['status' => 'inactive']);
            } elseif (str_starts_with($revocation, 'export_') || $revocation === 'report_export_category') {
                try {
                    $second = DB::connection('mysql_p01_second');
                    if ($revocation === 'export_membership') {
                        $second->table('finance_scope_members')->where('finance_scope_id', $scope->id)
                            ->where('user_id', $actor->id)->update(['status' => 'inactive']);
                    } elseif ($revocation === 'export_permission') {
                        $permissionId = $second->table('permissions')->where('name', 'transactions.export')->value('id');
                        $second->table('role_has_permissions')->where('role_id', $projectRole->id)
                            ->where('permission_id', $permissionId)->delete();
                    } else {
                        $second->table('role_category_permissions')->where('role_id', $projectRole->id)->delete();
                    }
                } catch (\Illuminate\Database\QueryException $exception) {
                    if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) {
                        throw $exception;
                    }
                    $locked = true;
                }
            } elseif (in_array($revocation, ['category', 'category_snapshot'], true)) {
                DB::connection('mysql_p01_second')->table('role_category_permissions')
                    ->where('role_id', $projectRole->id)
                    ->delete();
            } else {
                $permissionName = $revocation === 'report_permission' ? 'reports.categories.view' : 'transactions.view';
                $permissionId = DB::connection('mysql_p01_second')->table('permissions')
                    ->where('name', $permissionName)->value('id');
                DB::connection('mysql_p01_second')->table('role_has_permissions')
                    ->where('role_id', $projectRole->id)
                    ->where('permission_id', $permissionId)
                    ->delete();
            }
        });

        if (in_array($revocation, ['organization_category_snapshot', 'organization_hierarchy_snapshot'], true)) {
            $request = \Illuminate\Http\Request::create('/organizations/'.$organization->code.'/reports/export/categories?scope=global_only');
            $request->setUserResolver(fn () => $actor);
            $request->attributes->set('financeScope', $organization);
            $response = app(PermissionProvider::class)->runInScope($organization,
                fn () => app(\App\Http\Controllers\ReportController::class)->export($request, 'categories'));
            $level = ob_get_level();
            try {
                \Illuminate\Testing\TestResponse::fromBaseResponse($response)->streamedContent();
                $this->fail('Changed organization grants must invalidate the export.');
            } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
                $this->assertTrue($revoked, 'The second connection must revoke the organization grant after the snapshot.');
                $this->assertSame(409, $exception->getInnerException()->getStatusCode());
                $this->assertSame('', ob_get_contents());
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }
            return;
        }

        if (str_starts_with($revocation, 'export_') || $revocation === 'report_export_category') {
            if ($revocation === 'report_export_category') {
                $request = \Illuminate\Http\Request::create('/organizations/'.$organization->code.'/reports/export/categories?scope=project_only');
                $request->setUserResolver(fn () => $actor);
                $request->attributes->set('financeScope', $organization);
                $response = app(PermissionProvider::class)->runInScope($organization,
                    fn () => app(\App\Http\Controllers\ReportController::class)->export($request, 'categories'));
                $csv = \Illuminate\Testing\TestResponse::fromBaseResponse($response)->streamedContent();
                $this->assertTrue($revoked, 'The second connection must attempt a revocation during organization CSV generation.');
                $this->assertTrue($locked, 'The project grant must remain locked through organization CSV generation.');
                $this->assertStringContainsString('300.000', $csv);
                $this->assertSame(1, DB::connection('mysql_p01_second')->table('role_category_permissions')
                    ->where('role_id', $projectRole->id)->delete());
                return;
            }
            $request = \Illuminate\Http\Request::create('/projects/'.$project->code.'/transactions/export');
            $request->setUserResolver(fn () => $actor);
            $response = app(\App\Http\Controllers\Projects\ProjectTransactionController::class)->export($request, $project);
            $csv = \Illuminate\Testing\TestResponse::fromBaseResponse($response)->streamedContent();
            $this->assertTrue($revoked, 'The second connection must attempt a revocation during generation.');
            $this->assertTrue($locked, 'Revocation must wait until generation has finished.');
            $this->assertStringContainsString('Concurrency private expense', $csv);
            $second = DB::connection('mysql_p01_second');
            if ($revocation === 'export_membership') {
                $changed = $second->table('finance_scope_members')->where('finance_scope_id', $scope->id)
                    ->where('user_id', $actor->id)->update(['status' => 'inactive']);
            } elseif ($revocation === 'export_permission') {
                $permissionId = $second->table('permissions')->where('name', 'transactions.export')->value('id');
                $changed = $second->table('role_has_permissions')->where('role_id', $projectRole->id)
                    ->where('permission_id', $permissionId)->delete();
            } else {
                $changed = $second->table('role_category_permissions')->where('role_id', $projectRole->id)->delete();
            }
            $this->assertSame(1, $changed);
            return;
        }

        $report = app(RollUpReportService::class)->handle($organization, $actor,
            $revocation === 'transaction_date_update' ? ['date_from' => '2026-12-01', 'date_to' => '2026-12-01'] : []);

        $this->assertTrue($revoked, 'Second MySQL connection must revoke access during report generation.');
        if ($revocation === 'project_change_revoked') {
            $this->assertSame(0, $report['totals']['transactions_count']);
            $this->assertSame([], $report['rows']);
            return;
        } elseif ($revocation === 'project_change_begins') {
            $this->assertSame(1, $report['totals']['transactions_count']);
            try {
                app(RollUpReportService::class)->handle($organization, $actor);
                $this->fail('A later report must see the active conversion.');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            return;
        } elseif ($revocation === 'org_timezone_update') {
            $this->assertSame(1, $report['totals']['transactions_count']);
            $this->assertSame('2026-12-01', $report['rows'][0]['transactions'][0]['transaction_date']);
            $next = app(RollUpReportService::class)->handle($organization, $actor);
            $this->assertSame('2026-11-30', $next['rows'][0]['transactions'][0]['transaction_date']);
            return;
        } elseif ($revocation === 'transaction_date_update') {
            $this->assertSame(1, $report['totals']['transactions_count']);
            $this->assertSame('2026-12-01', $report['rows'][0]['transactions'][0]['transaction_date']);
            $this->assertSame('2026-12-02', DB::connection('mysql_p01_second')->table('transactions')->where('id', $transaction->id)->value('transaction_date'));
            return;
        } elseif ($revocation === 'detail_permission') {
            $this->assertSame(1, $report['totals']['transactions_count']);
            $this->assertSame([], $report['rows'][0]['transactions']);
            $this->assertStringNotContainsString('Concurrency private expense', json_encode($report));
        } else {
            $this->assertSame(0, $report['totals']['transactions_count']);
            $this->assertSame([], $report['rows']);
        }
        if (in_array($revocation, ['membership', 'legacy_membership'], true)) {
            $this->assertSame('inactive', DB::connection('mysql_p01_second')->table('finance_scope_members')
                ->where('finance_scope_id', $scope->id)->where('user_id', $actor->id)->value('status'));
        } elseif ($revocation === 'hierarchy_snapshot') {
            $this->assertSame((int) $otherLeaf->id, (int) DB::connection('mysql_p01_second')
                ->table('sub_categories')->where('id', $transactionLeaf->id)->value('parent_id'));
        } elseif (in_array($revocation, ['category', 'category_snapshot'], true)) {
            $this->assertSame(0, DB::connection('mysql_p01_second')->table('role_category_permissions')
                ->where('role_id', $projectRole->id)->count());
        } else {
            $permissionName = $revocation === 'report_permission' ? 'reports.categories.view' : 'transactions.view';
            $this->assertFalse(DB::connection('mysql_p01_second')->table('role_has_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->where('role_has_permissions.role_id', $projectRole->id)
                ->where('permissions.name', $permissionName)->exists());
        }
    }
}
