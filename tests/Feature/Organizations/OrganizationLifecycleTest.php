<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScopeMember;
use App\Models\FinanceScopeInvitation;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Modules\Cashbook\Application\RecordTransaction;
use App\Services\Organizations\OrganizationLifecycleService;
use App\Services\Projects\ProjectInvitationService;
use App\Services\Reports\ReportingScopeLock;
use App\Services\Scopes\OrganizationScopeService;
use App\Services\Scopes\WorkspaceEntryResolver;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OrganizationLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['finmanage.organization_lifecycle_enabled' => true]);
    }

    public function test_timezone_owner_can_open_scope_settings_when_lifecycle_is_disabled(): void
    {
        config(['finmanage.organization_lifecycle_enabled' => false, 'finmanage.timezone_change_enabled' => true]);
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Timezone settings', 'code' => 'TZ-SETTINGS']);
        $this->actingAs($owner)->get("/organizations/{$org->code}/settings")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('activeScope.timezoneChangeAvailable', true)
                ->where('lifecycleEnabled', false));
        $this->patchJson("/organizations/{$org->code}/settings", [])->assertNotFound();
    }

    public function test_archived_organization_has_read_only_entry_for_limited_readers(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Archived readers', 'code' => 'ARCHIVED-READERS']);
        $readers = [];
        foreach (['transactions' => 'transactions.view', 'accounts' => 'accounts.view', 'categories' => 'categories.view', 'budgets' => 'budgets.view', 'goals' => 'goals.view'] as $path => $permission) {
            $reader = User::factory()->create(['status' => 'active']);
            $role = Role::create(['finance_scope_id' => $scope->id, 'name' => "reader-$path", 'guard_name' => 'web']);
            $role->givePermissionTo($permission);
            FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $reader->id, 'status' => 'active']);
            app(PermissionProvider::class)->assignRole($reader, $scope, $role->id);
            $readers[$path] = $reader;
        }
        $lifecycle = app(OrganizationLifecycleService::class);
        $lifecycle->update($owner, $scope, $scope->name, 'archived', $lifecycle->version($scope));
        foreach ($readers as $path => $reader) {
            $url = "/organizations/ARCHIVED-READERS/$path";
            $this->assertSame($url, app(WorkspaceEntryResolver::class)->organization($reader, $scope->fresh()));
            $this->actingAs($reader)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('activeScope.writable', false));
        }
    }

    public function test_owner_can_archive_and_restore_while_parent_blocks_project_writes(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Lifecycle', 'code' => 'LIFECYCLE']);
        $this->actingAs($owner)->post('/projects', ['organization_id' => $org->id, 'name' => 'Child', 'code' => 'CHILD-LIFECYCLE', 'status' => 'active'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $project = Project::where('code', 'CHILD-LIFECYCLE')->firstOrFail();
        $base = "/organizations/{$org->code}/settings";
        $this->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Organizations/Settings')->where('organization.id', $org->id));
        $service = app(OrganizationLifecycleService::class);
        $version = $service->version($org);
        $this->patch($base, ['name' => 'Lifecycle', 'status' => 'archived', 'version' => $version])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('archived', $org->fresh()->status);
        $this->assertSame('active', $project->fresh()->status);
        $this->get($base)->assertOk();
        $this->get("/organizations/{$org->code}/transactions")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('activeScope.writable', false)->where('activeScope.isOwner', true)
                ->where('can_create', false)->where('can_update', false)
                ->where('can_delete', false)->where('can_pay', false)->where('can_import', false));
        $this->get("/projects/{$project->code}/transactions")->assertOk();
        $this->get("/projects/{$project->code}/transactions")->assertInertia(fn (Assert $page) => $page->where('activeScope.writable', false));
        $this->get('/projects')->assertOk()->assertInertia(fn (Assert $page) => $page->where('projects.0.id', $project->id)
            ->where('projects.0.can_update', false)->where('projects.0.can_delete', false));
        $this->postJson('/projects', ['organization_id' => $org->id, 'name' => 'Blocked', 'code' => 'BLOCKED-LIFECYCLE', 'status' => 'active'])->assertUnprocessable();
        $this->postJson("/projects/{$project->code}/categories", ['name' => 'Blocked category', 'type' => 'expense'])->assertNotFound();
        $this->postJson("/projects/{$project->code}/roles", ['name' => 'blocked_role', 'display_name' => 'Blocked role', 'permissions' => [], 'category_scope' => []])->assertNotFound();
        try {
            app(RecordTransaction::class)->handleProject($owner, $project, []);
            $this->fail('The Project writer must not run while the parent is archived.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $this->assertDatabaseMissing('categories', ['finance_scope_id' => $project->finance_scope_id, 'name' => 'Blocked category']);
        $this->assertDatabaseMissing('roles', ['finance_scope_id' => $project->finance_scope_id, 'name' => 'blocked_role']);
        $this->patchJson("/projects/{$project->code}", ['name' => 'Must not change', 'code' => $project->code, 'status' => 'active'])->assertNotFound();
        $this->assertSame('Child', $project->fresh()->name);
        $this->postJson("/organizations/{$org->code}/accounts", ['name' => 'Blocked', 'type' => 'cash', 'currency' => 'VND', 'opening_balance' => '0'])->assertNotFound();
        $this->postJson("/organizations/{$org->code}/transactions/import/preview", [])->assertForbidden();
        $this->postJson("/projects/{$project->code}/transactions/import/preview", [])->assertForbidden();
        $this->assertDatabaseMissing('transaction_import_batches', ['finance_scope_id' => $org->id]);
        $this->assertDatabaseMissing('transaction_import_batches', ['finance_scope_id' => $project->finance_scope_id]);
        $this->patch($base, ['name' => 'Lifecycle restored', 'status' => 'active', 'version' => $service->version($org->fresh())])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('active', $org->fresh()->status);
        $this->patch("/projects/{$project->code}", ['name' => 'After restore', 'code' => $project->code, 'status' => 'active'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('After restore', $project->fresh()->name);
        $this->patchJson($base, ['name' => 'Stale', 'status' => 'archived', 'version' => $version])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $org->id, 'actor_user_id' => $owner->id, 'action' => 'organization.archived']);
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $org->id, 'actor_user_id' => $owner->id, 'action' => 'organization.restored']);
    }

    public function test_non_owner_cannot_change_or_open_lifecycle_settings_even_with_owner_role(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Private owner', 'code' => 'PRIVATE-OWNER']);
        FinanceScopeMember::create(['finance_scope_id' => $org->id, 'user_id' => $other->id, 'status' => 'active']);
        $role = Role::where('finance_scope_id', $org->id)->where('name', 'organization-owner')->firstOrFail();
        app(PermissionProvider::class)->assignRole($other, $org, $role->id);
        $base = "/organizations/{$org->code}/settings";
        $this->actingAs($other)->get($base)->assertForbidden();
        $this->patchJson($base, ['name' => $org->name, 'status' => 'archived', 'version' => app(OrganizationLifecycleService::class)->version($org)])->assertForbidden();
        $this->assertSame('active', $org->fresh()->status);
    }

    public function test_reporting_lock_rechecks_current_status_even_when_given_stale_scope(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Stale report scope', 'code' => 'STALE-REPORT']);
        $stale = clone $org;
        app(OrganizationLifecycleService::class)->update($owner, $org, $org->name, 'archived', app(OrganizationLifecycleService::class)->version($org));

        try {
            DB::transaction(fn () => app(ReportingScopeLock::class)->acquire($stale));
            $this->fail('A report mutation cannot use an archived Organization.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $this->assertSame('archived', $org->fresh()->status);
    }

    public function test_inactive_membership_cannot_restore_and_disabled_feature_is_not_exposed(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Owner lifecycle', 'code' => 'OWNER-LIFECYCLE']);
        $service = app(OrganizationLifecycleService::class);
        $service->update($owner, $org, $org->name, 'archived', $service->version($org));
        FinanceScopeMember::where('finance_scope_id', $org->id)->where('user_id', $owner->id)->update(['status' => 'inactive']);
        $base = "/organizations/{$org->code}/settings";
        $this->actingAs($owner)->patchJson($base, ['name' => $org->name, 'status' => 'active', 'version' => $service->version($org->fresh())])->assertNotFound();
        $this->assertSame('archived', $org->fresh()->status);

        config(['finmanage.organization_lifecycle_enabled' => false]);
        $this->get($base)->assertNotFound();
    }

    public function test_owner_with_active_membership_can_find_and_restore_without_scoped_role(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $org = FinanceScope::create(['type' => 'organization', 'name' => 'Owner recovery', 'code' => 'OWNER-RECOVERY', 'status' => 'archived', 'owner_user_id' => $owner->id]);
        FinanceScopeMember::create(['finance_scope_id' => $org->id, 'user_id' => $owner->id, 'status' => 'active']);
        $base = '/organizations/OWNER-RECOVERY/settings';
        $this->actingAs($owner)->get('/personal/finance')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('availableScopes.groups.organizations.0.id', $org->id)
                ->where('availableScopes.groups.organizations.0.href', $base));
        $this->get($base)->assertOk();
        $service = app(OrganizationLifecycleService::class);
        $this->patch($base, ['name' => $org->name, 'status' => 'active', 'version' => $service->version($org)])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('active', $org->fresh()->status);
        $this->get('/organizations/OWNER-RECOVERY/transactions')->assertNotFound();
    }

    public function test_archived_parent_blocks_project_invitation_registration_and_decline(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $invitee = User::factory()->create(['status' => 'active', 'email' => 'decline-lifecycle@example.test']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Invitation lifecycle', 'code' => 'INVITATION-LIFECYCLE']);
        $this->actingAs($owner)->post('/projects', ['organization_id' => $org->id, 'name' => 'Child invitations', 'code' => 'CHILD-INVITATIONS', 'status' => 'active'])->assertSessionHasNoErrors();
        $project = Project::where('code', 'CHILD-INVITATIONS')->firstOrFail();
        $role = Role::where('finance_scope_id', $project->finance_scope_id)->firstOrFail();
        $makeInvitation = fn (string $email, string $token) => FinanceScopeInvitation::create([
            'finance_scope_id' => $project->finance_scope_id, 'email' => $email, 'role_id' => $role->id,
            'invited_by_user_id' => $owner->id, 'status' => 'pending', 'token_hash' => Hash::make($token),
            'token_digest' => hash('sha256', $token), 'expires_at' => now()->addDay(),
        ]);
        $register = $makeInvitation('register-lifecycle@example.test', 'registration-lifecycle-token');
        $decline = $makeInvitation($invitee->email, 'decline-lifecycle-token');
        $expired = $makeInvitation('expired-lifecycle@example.test', 'expired-lifecycle-token');
        $expired->update(['expires_at' => now()->subSecond()]);
        $service = app(OrganizationLifecycleService::class);
        $service->update($owner, $org, $org->name, 'archived', $service->version($org));
        auth()->logout();
        $this->get('/project-invitations/registration-lifecycle-token')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('invitation.scope_available', false));
        $this->postJson('/project-invitations/registration-lifecycle-token/register', [
            'name' => 'Blocked registration', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertUnprocessable()->assertJsonValidationErrors('invitation');
        $this->assertDatabaseMissing('users', ['email' => 'register-lifecycle@example.test']);
        $this->flushSession();
        $this->actingAs($invitee)->postJson('/project-invitations/decline-lifecycle-token/decline')->assertUnprocessable()->assertJsonValidationErrors('invitation');
        $this->assertSame('pending', $register->fresh()->status);
        $this->assertSame('pending', $decline->fresh()->status);
        try {
            app(ProjectInvitationService::class)->resolve('expired-lifecycle-token');
            $this->fail('An expired invitation must never be accepted.');
        } catch (AuthorizationException) {
            $this->assertSame('pending', $expired->fresh()->status);
        }
        $current = $org->fresh();
        $service->update($owner, $current, $current->name, 'active', $service->version($current));
        try {
            app(ProjectInvitationService::class)->resolve('expired-lifecycle-token');
            $this->fail('Restoring must not make an expired invitation valid.');
        } catch (AuthorizationException) {
            $this->assertSame('expired', $expired->fresh()->status);
        }
    }

    public function test_archived_organization_invitation_displays_unavailable_and_rejects_actions(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $invitee = User::factory()->create(['status' => 'active', 'email' => 'org-decline-lifecycle@example.test']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Organization invitation', 'code' => 'ORG-INVITE-LIFECYCLE']);
        $role = Role::where('finance_scope_id', $org->id)->firstOrFail();
        $create = fn (string $email, string $token) => FinanceScopeInvitation::create([
            'finance_scope_id' => $org->id, 'email' => $email, 'role_id' => $role->id, 'invited_by_user_id' => $owner->id,
            'status' => 'pending', 'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token), 'expires_at' => now()->addDay(),
        ]);
        $registered = $create('org-register-lifecycle@example.test', 'org-registration-lifecycle');
        $declined = $create($invitee->email, 'org-decline-lifecycle');
        $service = app(OrganizationLifecycleService::class);
        $service->update($owner, $org, $org->name, 'archived', $service->version($org));

        $this->get('/organization-invitations/org-registration-lifecycle')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('invitation.scope_available', false));
        $this->postJson('/organization-invitations/org-registration-lifecycle/register', [
            'name' => 'Blocked', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertUnprocessable()->assertJsonValidationErrors('invitation');
        $this->actingAs($invitee)->postJson('/organization-invitations/org-decline-lifecycle/decline')
            ->assertUnprocessable()->assertJsonValidationErrors('invitation');
        $this->assertDatabaseMissing('users', ['email' => 'org-register-lifecycle@example.test']);
        $this->assertSame('pending', $registered->fresh()->status);
        $this->assertSame('pending', $declined->fresh()->status);
    }
}
