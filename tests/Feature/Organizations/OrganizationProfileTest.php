<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Organizations\OrganizationLifecycleService;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private FinanceScope $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->owner = User::factory()->create(['status' => 'active']);
        $this->organization = app(OrganizationScopeService::class)->create($this->owner, [
            'name' => 'Legacy org', 'code' => 'PROFILE-EDIT',
        ]);
        $this->organization->update(['metadata' => ['other' => ['keep' => true], 'profile' => ['email' => 'old@example.test']]]);
    }

    private function version(): string
    {
        return app(OrganizationLifecycleService::class)->version($this->organization->fresh());
    }

    public function test_owner_updates_only_profile_preserving_other_metadata_and_optional_fields(): void
    {
        $url = '/organizations/PROFILE-EDIT/profile';
        $oldVersion = $this->version();
        $this->actingAs($this->owner)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Organizations/Profile')->where('profile.description', null)
            ->where('profile.email', 'old@example.test')->where('profileIncomplete', true)
            ->missing('organization.metadata'));
        $this->patch($url, ['description' => '  Mô tả mới  ', 'phone' => '+84901234567', 'version' => $oldVersion])
            ->assertRedirect()->assertSessionHasNoErrors();
        $metadata = $this->organization->fresh()->metadata;
        $this->assertSame(['keep' => true], $metadata['other']);
        $this->assertSame('Mô tả mới', $metadata['profile']['description']);
        $this->assertSame('old@example.test', $metadata['profile']['email']);
        $this->assertSame('+84901234567', $metadata['profile']['phone']);
        $this->assertNotSame($oldVersion, $this->version());
        $this->assertDatabaseHas('finance_scope_access_audits', ['finance_scope_id' => $this->organization->id, 'action' => 'organization.profile_updated']);
        $this->patch($url, ['description' => 'Mô tả mới', 'email' => '', 'version' => $this->version()])->assertSessionHasNoErrors();
        $this->assertNull($this->organization->fresh()->metadata['profile']['email']);
    }

    public function test_invalid_or_stale_profile_never_writes_and_noop_creates_no_audit(): void
    {
        $url = '/organizations/PROFILE-EDIT/profile';
        $version = $this->version();
        $this->actingAs($this->owner)->patchJson($url, ['description' => '  ', 'version' => $version])
            ->assertUnprocessable()->assertJsonValidationErrors('description');
        $this->patch($url, ['description' => 'First', 'version' => $version])->assertSessionHasNoErrors();
        $this->patchJson($url, ['description' => 'Stale', 'version' => $version])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertSame('First', $this->organization->fresh()->metadata['profile']['description']);
        $count = DB::table('finance_scope_access_audits')->where('finance_scope_id', $this->organization->id)->count();
        $current = $this->version();
        $revision = $this->organization->fresh()->data_revision;
        $this->patch($url, ['description' => 'First', 'version' => $current])->assertSessionHasNoErrors();
        $this->assertSame($current, $this->version());
        $this->assertSame($revision, $this->organization->fresh()->data_revision);
        $this->assertSame($count, DB::table('finance_scope_access_audits')->where('finance_scope_id', $this->organization->id)->count());
    }

    public function test_member_read_and_delegated_update_are_scoped_and_do_not_expose_metadata(): void
    {
        $reader = User::factory()->create(['status' => 'active']);
        FinanceScopeMember::create(['finance_scope_id' => $this->organization->id, 'user_id' => $reader->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $this->organization->id, 'name' => 'profile-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('projects.view');
        app(PermissionProvider::class)->assignRole($reader, $this->organization, $role->id);
        $url = '/organizations/PROFILE-EDIT/profile';
        $this->actingAs($reader)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canEdit', false)->missing('organization.metadata')->where('profile.email', 'old@example.test'));
        $this->patchJson($url, ['description' => 'Unauthorized', 'version' => $this->version()])->assertForbidden();
        $role->givePermissionTo('organizations.profile.update');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->patch($url, ['description' => 'Delegated', 'version' => $this->version()])->assertSessionHasNoErrors();
        $this->assertSame('Delegated', $this->organization->fresh()->metadata['profile']['description']);
        FinanceScopeMember::query()->where('finance_scope_id', $this->organization->id)->where('user_id', $reader->id)->update(['status' => 'inactive']);
        $this->patchJson($url, ['description' => 'Inactive', 'version' => $this->version()])->assertNotFound();
    }

    public function test_audit_failure_rolls_back_profile_version_and_revision(): void
    {
        if (DB::getDriverName() !== 'sqlite') $this->markTestSkipped('Trigger fixture is SQLite-specific.');
        DB::unprepared("CREATE TRIGGER p05b_fail_profile_audit BEFORE INSERT ON finance_scope_access_audits WHEN NEW.action = 'organization.profile_updated' BEGIN SELECT RAISE(ABORT, 'simulated audit failure'); END");
        $before = $this->organization->fresh();
        $version = $this->version();
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->owner)->patch('/organizations/PROFILE-EDIT/profile', ['description' => 'Must roll back', 'version' => $version]);
            $this->fail('Audit failure must abort the request.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('simulated audit failure', $exception->getMessage());
        }
        $this->assertSame($before->metadata, $this->organization->fresh()->metadata);
        $this->assertSame($before->data_revision, $this->organization->fresh()->data_revision);
        $this->assertSame($version, $this->version());
    }

    public function test_archive_and_restore_are_independent_of_missing_description(): void
    {
        config(['finmanage.organization_lifecycle_enabled' => true]);
        $url = '/organizations/PROFILE-EDIT/settings';
        $this->actingAs($this->owner)->patch($url, ['name' => $this->organization->name, 'status' => 'archived', 'version' => $this->version()])
            ->assertSessionHasNoErrors();
        $this->get('/organizations/PROFILE-EDIT/profile')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('profileIncomplete', true)->where('canEdit', false));
        $this->patch($url, ['name' => $this->organization->name, 'status' => 'active', 'version' => $this->version()])->assertSessionHasNoErrors();
        $this->assertSame('active', $this->organization->fresh()->status);
    }

    public function test_system_admin_without_membership_cannot_read_profile(): void
    {
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $this->actingAs($admin)->get('/organizations/PROFILE-EDIT/profile')->assertNotFound();
    }

    public function test_permission_migration_grants_existing_org_owner_role_only_and_is_repeatable(): void
    {
        $scope = FinanceScope::create(['type' => 'organization', 'name' => 'Existing', 'code' => 'PROFILE-EXISTING', 'status' => 'active']);
        $ownerRole = Role::create(['finance_scope_id' => $scope->id, 'name' => 'organization-owner', 'guard_name' => 'web']);
        $memberRole = Role::create(['finance_scope_id' => $scope->id, 'name' => 'member', 'guard_name' => 'web']);
        $permission = DB::table('permissions')->where('name', 'organizations.profile.update')->where('guard_name', 'web')->value('id');
        $this->assertDatabaseMissing('role_has_permissions', ['role_id' => $ownerRole->id, 'permission_id' => $permission]);
        $migration = require database_path('migrations/2026_12_25_000005_add_organization_profile_permission.php');
        $migration->up();
        $migration->up();
        $this->assertDatabaseHas('role_has_permissions', ['role_id' => $ownerRole->id, 'permission_id' => $permission]);
        $this->assertDatabaseMissing('role_has_permissions', ['role_id' => $memberRole->id, 'permission_id' => $permission]);
        $this->assertSame(1, DB::table('role_has_permissions')->where('role_id', $ownerRole->id)->where('permission_id', $permission)->count());
    }

    public function test_completing_one_legacy_organization_does_not_change_another(): void
    {
        $other = app(OrganizationScopeService::class)->create($this->owner, ['name' => 'Other legacy', 'code' => 'PROFILE-OTHER']);
        $service = app(\App\Services\Organizations\OrganizationProfileService::class);
        $missing = fn () => collect([$this->organization->fresh(), $other->fresh()])
            ->filter(fn ($scope) => trim((string) $service->profile($scope)['description']) === '')->pluck('id')->all();
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $this->actingAs($admin)->get('/admin/data-quality')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('checks.organizations_missing_description', fn ($count) => $count >= 2)
            ->where('examples.organizations_missing_description', fn ($rows) => collect($rows)->contains('id', $this->organization->id)
                && collect($rows)->contains('id', $other->id)));
        $before = collect(FinanceScope::query()->where('type', 'organization')->get())
            ->filter(fn ($scope) => trim((string) $service->profile($scope)['description']) === '')->count();
        $this->assertCount(2, $missing());
        $this->actingAs($this->owner)->patch('/organizations/PROFILE-EDIT/profile', [
            'description' => 'Verified source', 'version' => $this->version(),
        ])->assertSessionHasNoErrors();
        $this->assertSame([$other->id], array_values($missing()));
        $this->assertNull($service->profile($other->fresh())['description']);
        $this->actingAs($admin)->get('/admin/data-quality')->assertInertia(fn (Assert $page) => $page
            ->where('checks.organizations_missing_description', $before - 1)
            ->where('examples.organizations_missing_description', fn ($rows) => ! collect($rows)->contains('id', $this->organization->id)
                && collect($rows)->contains('id', $other->id)));
    }
}
