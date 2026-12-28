<?php

namespace Tests\Feature\Ui;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ProjectFixture;
use Tests\TestCase;

class OrganizationPortfolioMySqlTest extends TestCase
{
    public function test_portfolio_rechecks_project_permission_after_snapshot_on_mysql(): void
    {
        if (DB::getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(PermissionSeeder::class);
        $actor = User::factory()->create(['status' => 'active']);
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $project = ProjectFixture::create(['created_by_user_id' => $actor->id, 'name' => 'Portfolio race', 'code' => 'PORTFOLIO-RACE']);
        $orgRole = Role::create(['finance_scope_id' => $organization->id, 'name' => 'portfolio-org-race', 'guard_name' => 'web']);
        $orgRole->givePermissionTo('projects.view');
        FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $actor->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($actor, $organization, $orgRole->id);
        $role = Role::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id,
            'name' => 'portfolio-race-reporter', 'guard_name' => 'web']);
        $role->givePermissionTo('reports.categories.view');
        FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $actor->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($actor, $project->financeScope, $role->id);
        config(['database.connections.mysql_portfolio_second' => $config]);
        $second = DB::connection('mysql_portfolio_second');
        $permissionId = (int) DB::table('permissions')->where('name', 'reports.categories.view')->value('id');
        $changed = false;
        DB::listen(function (QueryExecuted $event) use (&$changed, $second, $role, $permissionId): void {
            if ($changed || ! str_contains(strtolower($event->sql), 'from `projects`')
                || ! str_contains(strtolower($event->sql), 'order by')) return;
            $changed = true;
            $second->table('role_has_permissions')->where('role_id', $role->id)->where('permission_id', $permissionId)->delete();
        });
        $this->actingAs($actor)->get('/organizations/'.$organization->code.'/projects')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('projects.0.finance', null)->where('projects.0.coverage', null));
        $this->assertTrue($changed);
    }
}
