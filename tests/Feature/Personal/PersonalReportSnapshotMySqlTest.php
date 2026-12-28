<?php

namespace Tests\Feature\Personal;

use App\Http\Controllers\Personal\PersonalReportController;
use App\Http\Controllers\Personal\PersonalDashboardController;
use App\Http\Controllers\Personal\PersonalTransactionController;
use App\Http\Controllers\Personal\PersonalAccountController;
use App\Http\Controllers\Personal\PersonalBudgetController;
use App\Http\Controllers\Personal\PersonalGoalController;
use App\Http\Controllers\Personal\PersonalContributionController;
use App\Http\Controllers\Personal\PersonalTeamPaymentController;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Goal;
use App\Models\FinanceScope;
use App\Models\FinanceOperation;
use App\Models\TeamContribution;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class PersonalReportSnapshotMySqlTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved isolated MySQL test database.');
        }
        parent::setUp();
        $config = config('database.connections.mysql');
        if (($config['host'] ?? null) !== '127.0.0.1' || (string) ($config['port'] ?? '') !== '3306'
            || ($config['database'] ?? null) !== 'finmanage_p01_test' || ! empty($config['unix_socket']) || ! empty($config['url'])) {
            throw new \RuntimeException('Refusing to reset a database outside the approved local test target.');
        }
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        config(['database.connections.p02_report_second' => $config]);
    }

    public function test_personal_report_export_uses_one_snapshot_when_conversion_begins_during_read(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $category = Category::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Export category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'category_id' => $category->id, 'name' => 'Export leaf']);
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Export account', 'currency' => 'VND']);
        $transaction = Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Snapshot export', 'amount' => '100', 'transaction_date' => '2026-12-01']);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'personal-export-snapshot', 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => 'timezone-1', 'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]);
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $scope, $run, $transaction): void {
            if ($changed || $query->connectionName !== 'mysql' || ! str_contains(strtolower($query->sql), 'owner_user_id')
                || ! str_contains(strtolower($query->sql), 'finance_scopes')) return;
            $changed = true;
            DB::connection('p02_report_second')->transaction(function () use ($scope, $run, $transaction): void {
                DB::connection('p02_report_second')->table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
                DB::connection('p02_report_second')->table('transactions')->where('id', $transaction->id)
                    ->update(['amount' => '200', 'transaction_date' => '2026-11-30']);
            });
        });
        $request = Request::create('/personal/finance/reports/export', 'GET');
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('personalFinanceScope', $scope);
        $response = app(PersonalReportController::class)->export($request);
        ob_start();
        $response->sendContent();
        $csv = ob_get_clean();
        $this->assertTrue($changed);
        $this->assertStringContainsString('2026-12-01', $csv);
        $this->assertStringContainsString('100.000', $csv);
        $this->assertStringNotContainsString('200.000', $csv);
        try {
            app(PersonalReportController::class)->export($request);
            $this->fail('A later export must see the active conversion.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    public static function personalReaders(): array
    {
        return ['report' => ['report'], 'dashboard and calendar data' => ['dashboard'], 'transaction list' => ['transactions'],
            'accounts' => ['accounts'], 'budgets' => ['budgets'], 'goals' => ['goals']];
    }

    #[DataProvider('personalReaders')]
    public function test_personal_reader_uses_one_snapshot_when_conversion_begins_during_read(string $page): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $category = Category::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Snapshot category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'category_id' => $category->id, 'name' => 'Snapshot leaf']);
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Snapshot account', 'currency' => 'VND']);
        $transaction = Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Snapshot transaction', 'amount' => '100', 'transaction_date' => '2026-12-01']);
        $budget = Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-12-01', 'amount' => '1000', 'currency_snapshot' => 'VND']);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'name' => 'Snapshot goal', 'target_amount' => '1000', 'target_date' => '2026-12-01']);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'personal-report-snapshot', 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => 'timezone-1', 'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]);

        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $scope, $run, $transaction, $budget, $goal, $account): void {
            if ($changed || $query->connectionName !== 'mysql' || ! str_contains(strtolower($query->sql), 'owner_user_id')
                || ! str_contains(strtolower($query->sql), 'finance_scopes')) return;
            $changed = true;
            DB::connection('p02_report_second')->transaction(function () use ($scope, $run, $transaction, $budget, $goal, $account): void {
                DB::connection('p02_report_second')->table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
                // Change a visible value to distinguish the two snapshots.
                DB::connection('p02_report_second')->table('transactions')->where('id', $transaction->id)
                    ->update(['amount' => '200', 'transaction_date' => '2026-11-30']);
                DB::connection('p02_report_second')->table('budgets')->where('id', $budget->id)->update(['period_start' => '2026-11-30']);
                DB::connection('p02_report_second')->table('goals')->where('id', $goal->id)->update(['target_date' => '2026-11-30']);
                DB::connection('p02_report_second')->table('accounts')->where('id', $account->id)->update(['opening_balance' => '300']);
            });
        });
        $path = match ($page) { 'report' => '/personal/finance/reports', 'dashboard' => '/personal/finance',
            default => '/personal/finance/'.$page };
        $request = Request::create($path, 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('personalFinanceScope', $scope);
        $controller = match ($page) { 'report' => app(PersonalReportController::class),
            'transactions' => app(PersonalTransactionController::class), 'accounts' => app(PersonalAccountController::class),
            'budgets' => app(PersonalBudgetController::class), 'goals' => app(PersonalGoalController::class),
            default => app(PersonalDashboardController::class) };
        $render = fn () => $page === 'dashboard' ? $controller($request) : $controller->index($request);
        $response = $render()->toResponse($request)->getData(true);

        $this->assertTrue($changed);
        if (in_array($page, ['report', 'dashboard', 'transactions'], true)) $this->assertSame('100.000', $response['props']['summary']['expense_total']);
        if ($page === 'dashboard') $this->assertSame('2026-12-01', $response['props']['calendar_events'][0]['start']);
        if ($page === 'transactions') $this->assertStringStartsWith('2026-12-01', $response['props']['items']['data'][0]['transaction_date']);
        if ($page === 'accounts') $this->assertEquals('-100.000', $response['props']['accounts'][0]['current_balance']);
        if ($page === 'budgets') $this->assertSame('2026-12-01', $response['props']['budgets'][0]['period_start']);
        if ($page === 'goals') $this->assertStringStartsWith('2026-12-01', $response['props']['goals'][0]['target_date']);
        try {
            $render();
            $this->fail('A later report must see the active conversion.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    public static function linkedReaders(): array
    {
        return ['contributions' => ['contributions'], 'obligations' => ['team-payments']];
    }

    #[DataProvider('linkedReaders')]
    public function test_linked_reader_uses_one_snapshot_when_related_team_starts_conversion(string $page): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => $user->id, 'name' => 'Snapshot team',
            'code' => 'P02-LINKED-SNAPSHOT', 'status' => 'active', 'business_timezone' => 'Asia/Ho_Chi_Minh']);
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-12-01',
            'period_end' => '2026-12-31', 'currency' => 'VND', 'status' => 'closed']);
        TeamMemberSettlement::create(['finance_scope_id' => $team->id, 'batch_id' => $batch->id,
            'member_user_id' => $user->id, 'amount_due' => '100', 'amount_paid' => '0', 'status' => 'open']);
        $operation = FinanceOperation::create(['type' => 'team_contribution', 'status' => 'confirmed',
            'idempotency_key' => 'p02-linked-snapshot', 'initiated_by_user_id' => $user->id, 'occurred_at' => now()]);
        $contribution = TeamContribution::create(['finance_scope_id' => $team->id, 'finance_operation_id' => $operation->id,
            'contributor_user_id' => $user->id, 'entry_mode' => 'team_recorded', 'amount' => '100', 'contributed_at' => '2026-12-01']);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'p02-linked-read', 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => 'timezone-1', 'scope_id' => $team->id, 'created_at' => now(), 'updated_at' => now()]);
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $team, $run, $batch, $contribution): void {
            if ($changed || $query->connectionName !== 'mysql' || ! str_contains(strtolower($query->sql), 'owner_user_id')
                || ! str_contains(strtolower($query->sql), 'finance_scopes')) return;
            $changed = true;
            DB::connection('p02_report_second')->transaction(function () use ($team, $run, $batch, $contribution): void {
                DB::connection('p02_report_second')->table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
                DB::connection('p02_report_second')->table('team_settlement_batches')->where('id', $batch->id)->update(['period_start' => '2026-11-30']);
                DB::connection('p02_report_second')->table('team_contributions')->where('id', $contribution->id)->update(['contributed_at' => '2026-11-30']);
            });
        });
        $request = Request::create('/personal/finance/'.$page, 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('personalFinanceScope', $scope);
        $controller = $page === 'contributions' ? app(PersonalContributionController::class) : app(PersonalTeamPaymentController::class);
        $response = $controller->index($request)->toResponse($request)->getData(true);
        $this->assertTrue($changed);
        $this->assertSame('2026-12-01', $page === 'contributions'
            ? $response['props']['contributions']['data'][0]['contributed_at'] : $response['props']['obligations'][0]['period_start']);
        try {
            $controller->index($request);
            $this->fail('The next request must observe the related Team conversion.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    public static function revokeTeamAccess(): array
    {
        return ['role removed' => ['role'], 'membership removed' => ['membership']];
    }

    #[DataProvider('revokeTeamAccess')]
    public function test_contribution_page_does_not_disclose_conversion_after_team_access_is_revoked(string $change): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => $user->id, 'name' => 'Revoked private team',
            'code' => 'P02-PRIVATE-READER', 'status' => 'active', 'business_timezone' => 'Asia/Ho_Chi_Minh']);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $user->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $team->id, 'name' => 'P02 changing grant',
            'slug' => 'p02-changing-grant', 'guard_name' => 'web']);
        $role->givePermissionTo('teams.contributions.create');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $team, $role->id);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'p02-revoked-team', 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => 'timezone-1', 'scope_id' => $team->id, 'created_at' => now(), 'updated_at' => now()]);
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $team, $run, $user, $change): void {
            if ($changed || $query->connectionName !== 'mysql' || ! str_contains(strtolower($query->sql), 'owner_user_id')
                || ! str_contains(strtolower($query->sql), 'finance_scopes')) return;
            $changed = true;
            DB::connection('p02_report_second')->transaction(function () use ($team, $run, $user, $change): void {
                if ($change === 'role') {
                    DB::connection('p02_report_second')->table('model_has_roles')->where('finance_scope_id', $team->id)
                        ->where('model_type', $user->getMorphClass())->where('model_id', $user->id)->delete();
                } else {
                    DB::connection('p02_report_second')->table('finance_scope_members')->where('finance_scope_id', $team->id)
                        ->where('user_id', $user->id)->update(['status' => 'left']);
                }
                DB::connection('p02_report_second')->table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
            });
        });
        $request = Request::create('/personal/finance/contributions', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('personalFinanceScope', $scope);
        $response = app(PersonalContributionController::class)->index($request)->toResponse($request)->getData(true);
        $this->assertTrue($changed);
        $this->assertSame([], $response['props']['teams']);
        $this->assertSame([], $response['props']['contributions']['data']);
    }

    public static function teamReaders(): array
    {
        return ['report' => ['reports'], 'accounts' => ['accounts'], 'transactions' => ['transactions'],
            'dashboard' => ['dashboard'], 'contributions' => ['contributions'], 'settlements' => ['settlements']];
    }

    #[DataProvider('teamReaders')]
    public function test_team_reader_holds_scope_lock_until_response_data_is_built(string $page): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(\App\Services\Teams\TeamScopeService::class)->createTeam($owner, ['name' => 'Locked report']);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'p02-team-report-lock', 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => 'timezone-1', 'scope_id' => $team->id, 'created_at' => now(), 'updated_at' => now()]);
        $second = DB::connection('p02_report_second');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $attempted = false;
        $blocked = false;
        DB::listen(function (QueryExecuted $query) use (&$attempted, &$blocked, $second, $team, $run): void {
            if ($attempted || $query->connectionName !== 'mysql' || ! str_contains(strtolower($query->sql), 'transactions')
                || ! str_starts_with(strtolower(ltrim($query->sql)), 'select')) return;
            $attempted = true;
            try {
                $second->table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
            } catch (\Illuminate\Database\QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            }
        });
        $request = Request::create('/teams/'.$team->code.($page === 'dashboard' ? '' : '/'.$page), 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn () => $owner);
        $controller = match ($page) {
            'accounts' => app(\App\Http\Controllers\Teams\TeamAccountController::class),
            'transactions' => app(\App\Http\Controllers\Teams\TeamTransactionController::class),
            'dashboard' => app(\App\Http\Controllers\Teams\TeamController::class),
            'contributions' => app(\App\Http\Controllers\Teams\TeamContributionController::class),
            'settlements' => app(\App\Http\Controllers\Teams\TeamSettlementController::class),
            default => app(\App\Http\Controllers\Teams\TeamReportController::class),
        };
        $render = fn () => app(\App\Contracts\Auth\PermissionProvider::class)->runInScope($team,
            fn () => $page === 'dashboard' ? $controller->show($request, $team) : $controller->index($request, $team));
        $render();
        $this->assertTrue($attempted);
        $this->assertTrue($blocked);
        $second->table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
        try {
            $render();
            $this->fail('The next report must see the active conversion.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    public static function revokedTeamReaders(): array
    {
        return [
            'report role' => ['reports', 'role'], 'report membership' => ['reports', 'membership'],
            'accounts role' => ['accounts', 'role'], 'accounts membership' => ['accounts', 'membership'],
            'transactions role' => ['transactions', 'role'], 'transactions membership' => ['transactions', 'membership'],
        ];
    }

    #[DataProvider('revokedTeamReaders')]
    public function test_team_reader_hides_active_conversion_when_route_access_becomes_stale(string $page, string $change): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(\App\Services\Teams\TeamScopeService::class)->createTeam($owner, ['name' => 'Revoked report']);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'p02-team-report-revoked', 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => 'timezone-1', 'scope_id' => $team->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
        if ($change === 'role') {
            DB::table('model_has_roles')->where('finance_scope_id', $team->id)->where('model_type', $owner->getMorphClass())
                ->where('model_id', $owner->id)->delete();
        } else {
            DB::table('finance_scope_members')->where('finance_scope_id', $team->id)->where('user_id', $owner->id)->update(['status' => 'left']);
        }
        $request = Request::create('/teams/'.$team->code.'/'.$page, 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn () => $owner);
        $controller = match ($page) {
            'accounts' => app(\App\Http\Controllers\Teams\TeamAccountController::class),
            'transactions' => app(\App\Http\Controllers\Teams\TeamTransactionController::class),
            default => app(\App\Http\Controllers\Teams\TeamReportController::class),
        };
        try {
            app(\App\Contracts\Auth\PermissionProvider::class)->runInScope($team,
                fn () => $controller->index($request, $team));
            $this->fail('Revoked access must not reveal the active conversion.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }
}
