<?php

namespace Tests\Feature\Scopes;

use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\User;
use App\Contracts\Auth\PermissionProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Services\Teams\TeamScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Database\Seeders\PermissionSeeder;
use Tests\TestCase;

class OrganizationProjectCreationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_system_admin_cannot_create_projects_in_an_organization_without_scoped_membership_and_permission(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $organization = app(\App\Services\Scopes\OrganizationScopeService::class)->create($owner, ['name' => 'Private organization', 'code' => 'PRIVATE-ORG']);
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $payload = ['name' => 'Unauthorized project', 'code' => 'UNAUTHORIZED-PROJECT', 'status' => 'active', 'organization_id' => $organization->id];

        $this->actingAs($admin)->get('/projects')->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('organizations', fn ($rows) => collect($rows)->doesntContain('id', $organization->id)));
        $this->post('/projects', $payload)->assertForbidden();
        $this->assertDatabaseMissing('projects', ['code' => $payload['code']]);

        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $admin->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $organization->id, 'name' => 'private-org-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('projects.view');
        app(PermissionProvider::class)->assignRole($admin, $organization, $role->id);
        $this->post('/projects', $payload)->assertForbidden();
        $this->assertDatabaseMissing('projects', ['code' => $payload['code']]);

        $role->givePermissionTo('projects.create');
        \App\Models\FinanceScopeMember::where('finance_scope_id', $organization->id)->where('user_id', $admin->id)->update(['status' => 'removed']);
        $this->get('/projects')->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->where('organizations', fn ($rows) => collect($rows)->doesntContain('id', $organization->id)));
        $this->post('/projects', $payload)->assertForbidden();
        $this->assertDatabaseMissing('projects', ['code' => $payload['code']]);

        \App\Models\FinanceScopeMember::where('finance_scope_id', $organization->id)->where('user_id', $admin->id)->update(['status' => 'active']);
        $this->post('/projects', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('projects', ['code' => $payload['code'], 'created_by_user_id' => $admin->id]);
    }

    public function test_owner_can_create_organization_and_project_with_explicit_parent(): void
    {
        $owner = User::factory()->create();
        $code = 'ORG'.Str::upper(Str::random(12));
        $this->actingAs($owner)->post('/organizations', ['name' => 'Owner organization', 'code' => $code, 'description' => 'Owner organization profile'])->assertStatus(302);
        $org = FinanceScope::where('type', 'organization')->where('code', $code)->firstOrFail();
        $this->assertSame($owner->id, $org->owner_user_id);
        $this->assertSame(1, DB::table('finance_scope_members')->where('finance_scope_id', $org->id)->where('user_id', $owner->id)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('model_has_roles')->where('finance_scope_id', $org->id)->where('model_id', $owner->id)->count());
        $this->assertTrue(app(PermissionProvider::class)->canInScope($owner, $org, 'transactions.view'));
        $this->assertTrue(app(PermissionProvider::class)->canInScope($owner, $org, 'transactions.create'));
        $this->post('/organizations', ['name' => 'Duplicate organization', 'code' => strtolower($code), 'description' => 'Duplicate profile'])->assertSessionHasErrors('code');
        $this->assertSame(1, FinanceScope::where('type', 'organization')->where('code', $code)->count());
        $this->get('/organizations/'.$org->code)->assertOk();
        $projectCode = 'P'.Str::upper(Str::random(12));
        $payload = ['name'=>'Child project', 'code'=>$projectCode, 'status'=>'active', 'organization_id'=>$org->id];
        $this->post('/projects', $payload)->assertStatus(302);
        $project = Project::where('code', $projectCode)->firstOrFail();
        $this->assertSame($org->id, $project->financeScope->parent_scope_id);
        $this->assertSame($owner->id, $project->financeScope->owner_user_id);
        $this->assertSame(1, DB::table('finance_scope_members')->where('finance_scope_id', $project->finance_scope_id)->where('user_id', $owner->id)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('model_has_roles')->where('finance_scope_id', $project->finance_scope_id)->where('model_id', $owner->id)->count());
        $this->assertDatabaseMissing('permissions', ['name' => 'accounts.global.use']);
        $this->assertFalse(app(PermissionProvider::class)->canInScope($owner, $project->financeScope, 'accounts.global.use'));
        $this->assertTrue(app(PermissionProvider::class)->canInScope($owner, $project->financeScope, 'accounts.create'));
        $this->get('/projects/'.$project->code)->assertOk();
        $this->post('/projects', $payload)->assertSessionHasErrors('code');
        $this->post('/projects', array_diff_key($payload, ['organization_id'=>true]))->assertSessionHasErrors('organization_id');
        $stranger = User::factory()->create();
        $this->actingAs($stranger)->post('/projects', [...$payload, 'code'=>'P'.Str::upper(Str::random(12))])->assertForbidden();
        $this->get('/organizations/'.$org->code)->assertNotFound();
    }

    public function test_workspace_urls_use_codes_and_enforce_access(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->post('/organizations', ['name' => 'Code organization', 'code' => 'ACME-ORG', 'description' => 'Organization profile'])
            ->assertRedirect('/organizations/ACME-ORG');
        $org = FinanceScope::where('type', 'organization')->where('code', 'ACME-ORG')->firstOrFail();
        $this->get('/organizations/ACME-ORG')->assertOk();
        $this->get('/organizations/'.$org->id)->assertNotFound();
        $this->post('/projects', ['name' => 'Code project', 'code' => 'BUILD-01', 'status' => 'active', 'organization_id' => $org->id])->assertRedirect();
        $project = Project::where('code', 'BUILD-01')->firstOrFail();
        $this->get('/projects/BUILD-01')->assertOk();
        $this->get('/projects/'.$project->id)->assertNotFound();
        $this->actingAs(User::factory()->create())->get('/organizations/ACME-ORG')->assertNotFound();
        $this->get('/projects/BUILD-01')->assertNotFound();
    }

    public function test_workspace_codes_reject_numeric_reserved_and_case_insensitive_duplicates(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->post('/organizations', ['name' => 'Code organization', 'code' => 'ACME-ORG', 'description' => 'Organization profile'])->assertRedirect();
        $org = FinanceScope::where('type', 'organization')->where('code', 'ACME-ORG')->firstOrFail();
        foreach (['', '123', 'create', 'acme-org'] as $code) {
            $this->post('/organizations', ['name' => 'Invalid', 'code' => $code, 'description' => 'Organization profile'])->assertSessionHasErrors('code');
        }
        $payload = ['name' => 'Code project', 'code' => 'BUILD-01', 'status' => 'active', 'organization_id' => $org->id];
        $this->post('/projects', $payload)->assertSessionHasNoErrors();
        foreach (['', '123', 'create', 'build-01'] as $code) {
            $this->post('/projects', [...$payload, 'code' => $code])->assertSessionHasErrors('code');
        }
    }

    public function test_project_code_is_reserved_across_organizations_even_when_archived(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->post('/organizations', ['name' => 'First organization', 'code' => 'ORG-FIRST', 'description' => 'First profile'])->assertSessionHasNoErrors();
        $this->post('/organizations', ['name' => 'Second organization', 'code' => 'ORG-SECOND', 'description' => 'Second profile'])->assertSessionHasNoErrors();
        $first = FinanceScope::where('type', 'organization')->where('code', 'ORG-FIRST')->firstOrFail();
        $second = FinanceScope::where('type', 'organization')->where('code', 'ORG-SECOND')->firstOrFail();
        $payload = ['name' => 'Original project', 'code' => 'SHARED-CODE', 'status' => 'archived', 'organization_id' => $first->id];
        $this->post('/projects', $payload)->assertSessionHasNoErrors();
        $original = Project::where('code', 'SHARED-CODE')->firstOrFail();
        $this->post('/projects', [...$payload, 'code' => 'shared-code', 'status' => 'active', 'organization_id' => $second->id])
            ->assertSessionHasErrors('code');
        $this->assertSame(1, Project::withTrashed()->whereRaw('LOWER(TRIM(code)) = ?', ['shared-code'])->count());
        $this->assertSame($first->id, $original->financeScope->parent_scope_id);
    }

    public function test_archived_organization_code_remains_reserved_and_wrong_type_urls_are_rejected(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->post('/organizations', ['name' => 'Archive candidate', 'code' => 'ARCHIVED-ORG', 'description' => 'Archive candidate profile'])
            ->assertSessionHasNoErrors();
        $organization = FinanceScope::where('type', 'organization')->where('code', 'ARCHIVED-ORG')->firstOrFail();
        $organization->update(['status' => 'archived']);
        $this->post('/organizations', ['name' => 'Duplicate', 'code' => 'archived-org', 'description' => 'Duplicate profile'])->assertSessionHasErrors('code');
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Team for type guard', 'code' => 'TEAM-TYPE-GUARD']);
        $this->get('/organizations/'.$team->code)->assertNotFound();
        $this->get('/teams/'.$organization->code)->assertNotFound();
        $this->assertSame(1, FinanceScope::where('type', 'organization')->where('code', 'ARCHIVED-ORG')->count());
    }

    public function test_new_team_has_its_own_owner_without_replacing_existing_roles(): void
    {
        $owner = User::factory()->create();
        $deletions = [];
        DB::listen(function ($event) use (&$deletions): void {
            if (preg_match('/^\s*delete\b/i', $event->sql)) $deletions[] = $event->sql;
        });
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Team '.Str::uuid()]);
        $this->assertNull($team->parent_scope_id);
        $this->assertSame($owner->id, $team->owner_user_id);
        $this->assertSame(1, DB::table('finance_scope_members')->where('finance_scope_id', $team->id)->where('user_id', $owner->id)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('model_has_roles')->where('finance_scope_id', $team->id)->where('model_id', $owner->id)->count());
        $this->assertSame([], $deletions);
    }
}
