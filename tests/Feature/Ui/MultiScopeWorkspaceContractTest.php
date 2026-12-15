<?php

namespace Tests\Feature\Ui;

use App\Enums\FinanceScopeType;
use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MultiScopeWorkspaceContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_split_entry_opens_transactions_and_rejects_nonmembers(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $outsider = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Expense team', 'code' => 'expense-team']);
        $base = '/teams/'.$team->code;

        $this->actingAs($owner)->get($base.'/splits')->assertRedirect($base.'/transactions');
        $this->get($base.'/transactions')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Teams/Transactions'));
        $this->actingAs($outsider)->get($base.'/splits')->assertNotFound();
    }

    public function test_obsolete_unscoped_organization_routes_are_unavailable(): void
    {
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        foreach (['/organization', '/organization/projects', '/organization/transactions', '/organization/accounts', '/organization/categories', '/organization/settings'] as $url) {
            $this->actingAs($admin)->get($url)->assertNotFound();
        }
    }

    public function test_organization_controllers_fail_closed_if_invoked_without_a_bound_scope(): void
    {
        Route::middleware(['web', 'auth'])->group(function (): void {
            Route::get('/test-no-scope-dashboard', \App\Http\Controllers\Organizations\OrganizationDashboardController::class);
            Route::get('/test-no-scope-mapping', [\App\Http\Controllers\Organizations\CategoryMappingController::class, 'index']);
            Route::get('/test-no-scope-report', [\App\Http\Controllers\Organizations\RollUpReportController::class, 'index']);
            Route::post('/test-no-scope-override', [\App\Http\Controllers\Organizations\TransactionCategoryOverrideController::class, 'store']);
        });
        $before = \App\Models\FinanceScope::where('code', 'default-organization')->count();
        $this->actingAs(User::factory()->create(['status' => 'active']));
        foreach (['dashboard', 'mapping', 'report'] as $name) {
            $this->get('/test-no-scope-'.$name)->assertNotFound();
        }
        $this->post('/test-no-scope-override')->assertNotFound();
        $this->assertSame($before, \App\Models\FinanceScope::where('code', 'default-organization')->count());
    }

    public function test_scope_workspace_route_contract_has_canonical_entries(): void
    {
        $routeNames = [
            'personal.finance.calendar.index',
            'personal.finance.team-payments.index',
            'organizations.projects.index',
            'organizations.transactions.index',
            'organizations.accounts.index',
            'organizations.categories.index',
            'organizations.members.index',
            'organizations.roles.index',
            'organizations.settings.index',
            'projects.mapping-status.index',
            'projects.settings.index',
            'teams.splits.index',
            'teams.roles.index',
            'teams.settings.index',
            'admin.index',
            'admin.users.index',
            'admin.scopes.index',
            'admin.invitations.index',
            'admin.data-quality.index',
            'admin.audit-log.index',
            'admin.settings.index',
        ];

        foreach ($routeNames as $routeName) {
            $this->assertTrue(Route::has($routeName), "{$routeName} route is missing from the scope workspace contract.");
        }
    }

    public function test_admin_scopes_route_renders_operational_inventory(): void
    {
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));

        $this->actingAs($admin)
            ->get('/admin/scopes')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Scopes')
                ->where('activeScope.kind', 'admin')
                ->has('scopes.data'));
    }

    public function test_organization_direct_finance_contract_routes_are_scope_aware(): void
    {
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $organization = app(OrganizationScopeService::class)->create($admin, [
            'name' => 'Acme Organization',
            'code' => 'ACME',
        ]);

        $this->actingAs($admin)
            ->get("/organizations/{$organization->code}/transactions")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Organizations/Transactions')
                ->where('activeScope.kind', FinanceScopeType::Organization->value)
                ->where('activeScope.id', $organization->id)
                ->where('organizationTransactionsEnabled', true)
                ->where('organization.id', $organization->id));
    }
}
