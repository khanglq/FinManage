<?php

namespace Tests\Feature\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Projects\ProjectInvitationService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProjectMemberAccessGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_membership_changes_respect_the_scope_fence_and_version(): void
    {
        $f = $this->fixture();
        $tag = (string) Str::uuid();
        $role = Role::create(['finance_scope_id' => $f['scope']->id, 'project_id' => $f['project']->id, 'name' => 'fence-'.$tag, 'guard_name' => 'web']);
        $before = (int) $f['scope']->fresh()->data_revision;
        $this->actingAs($f['actor'])->patch('/projects/'.$f['project']->code.'/members/'.$f['member']->id, ['role_id' => $role->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertGreaterThan($before, (int) $f['scope']->fresh()->data_revision);
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId(['run_key' => 'project-member-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $f['scope']->id, 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $f['scope']->id)->update(['active_change_id' => $run]);
        $this->patchJson('/projects/'.$f['project']->code.'/members/'.$f['member']->id, ['role_id' => $f['memberRole']->id])->assertStatus(409);
        $this->assertDatabaseHas('model_has_roles', ['finance_scope_id' => $f['scope']->id, 'model_id' => $f['member']->id, 'role_id' => $role->id]);
    }

    public function test_project_settings_lock_the_scope_before_the_project_row(): void
    {
        $f = $this->fixture();
        Role::query()->where('finance_scope_id', $f['scope']->id)->where('name', 'like', 'actor-%')->firstOrFail()
            ->givePermissionTo('projects.update');
        $order = [];
        \Illuminate\Support\Facades\DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$order): void {
            if ($query->connection->transactionLevel() < 2 || ! str_starts_with(strtolower($query->sql), 'select ')) return;
            if (str_contains($query->sql, 'from "finance_scopes"')) $order[] = 'scope';
            if (str_contains($query->sql, 'from "projects"')) $order[] = 'project';
        });
        \Illuminate\Support\Facades\DB::transaction(function () use ($f): void {
            $method = new \ReflectionMethod(\App\Http\Controllers\Projects\ProjectController::class, 'lockProjectAccess');
            $method->invoke(app(\App\Http\Controllers\Projects\ProjectController::class), $f['project'], $f['actor'], 'projects.update');
        });
        $this->assertContains('scope', $order);
        $this->assertContains('project', $order);
        $this->assertLessThan(array_search('project', $order, true), array_search('scope', $order, true));
    }

    public function test_project_invitation_acceptance_waits_for_scope_change(): void
    {
        $f = $this->fixture();
        Mail::fake();
        $invitee = User::factory()->create(['status' => 'active', 'email_verified_at' => now()]);
        $service = app(ProjectInvitationService::class);
        $invitation = $service->invite($f['project'], $invitee->email, $f['memberRole'], $f['actor']);
        $token = $invitation->plainToken;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId(['run_key' => 'project-accept-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $f['scope']->id, 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $f['scope']->id)->update(['active_change_id' => $run]);
        try {
            $service->accept($token, $invitee);
            $this->fail('Accepting membership must wait while the project scope is being converted.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $f['scope']->id, 'user_id' => $invitee->id]);
    }

    public function test_project_invitation_acceptance_waits_for_parent_change(): void
    {
        $f = $this->fixture();
        Mail::fake();
        $invitee = User::factory()->create(['status' => 'active', 'email_verified_at' => now()]);
        $service = app(ProjectInvitationService::class);
        $invitation = $service->invite($f['project'], $invitee->email, $f['memberRole'], $f['actor']);
        $token = $invitation->plainToken;
        $parentId = (int) $f['scope']->parent_scope_id;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId(['run_key' => 'project-accept-parent-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $parentId, 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => $run]);
        try {
            $service->accept($token, $invitee);
            $this->fail('Accepting membership must wait while the parent scope is being converted.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $f['scope']->id, 'user_id' => $invitee->id]);
    }

    public function test_project_invitation_decline_waits_for_parent_change(): void
    {
        $f = $this->fixture();
        Mail::fake();
        $invitee = User::factory()->create(['status' => 'active', 'email_verified_at' => now()]);
        $service = app(ProjectInvitationService::class);
        $invitation = $service->invite($f['project'], $invitee->email, $f['memberRole'], $f['actor']);
        $token = $invitation->plainToken;
        $parentId = (int) $f['scope']->parent_scope_id;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId(['run_key' => 'project-decline-parent-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $parentId, 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => $run]);
        try {
            $service->decline($token, $invitee);
            $this->fail('Declining membership must wait while the parent scope is being converted.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('pending', $invitation->fresh()->status);
    }

    public function test_project_membership_waits_when_parent_organization_is_changing(): void
    {
        $f = $this->fixture();
        $parentId = (int) $f['scope']->parent_scope_id;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId(['run_key' => 'project-parent-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $parentId, 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => $run]);
        $tag = (string) Str::uuid();
        $role = Role::create(['finance_scope_id' => $f['scope']->id, 'project_id' => $f['project']->id, 'name' => 'parent-fence-'.$tag, 'guard_name' => 'web']);
        $this->actingAs($f['actor'])->patchJson('/projects/'.$f['project']->code.'/members/'.$f['member']->id, ['role_id' => $role->id])
            ->assertStatus(409);
        $this->assertDatabaseHas('model_has_roles', ['finance_scope_id' => $f['scope']->id, 'model_id' => $f['member']->id, 'role_id' => $f['memberRole']->id]);
    }

    public function test_project_settings_wait_when_parent_organization_is_changing(): void
    {
        $f = $this->fixture();
        Role::query()->where('finance_scope_id', $f['scope']->id)->where('name', 'like', 'actor-%')->firstOrFail()
            ->givePermissionTo('projects.update');
        $parentId = (int) $f['scope']->parent_scope_id;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId(['run_key' => 'project-settings-parent-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $parentId, 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => $run]);
        $this->actingAs($f['actor'])->patchJson('/projects/'.$f['project']->code, [
            'name' => 'Must wait', 'code' => $f['project']->code, 'status' => 'active',
        ])->assertStatus(409);
        $this->assertNotSame('Must wait', $f['project']->fresh()->name);
    }

    private function fixture(string $memberStatus = 'active'): array
    {
        $this->seed(PermissionSeeder::class);
        $tag = (string) Str::uuid();
        $owner = User::factory()->create(['status' => 'active', 'email' => 'owner-'.$tag.'@b06.test']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'B06 '.$tag, 'code' => 'PM-'.substr($tag, 0, 8)])->refresh();
        $scope = $project->financeScope;
        $actor = User::factory()->create(['status' => 'active', 'email' => 'actor-'.$tag.'@b06.test']);
        $member = User::factory()->create(['status' => 'active', 'email' => 'member-'.$tag.'@b06.test']);
        $actorRole = Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'name' => 'actor-'.$tag, 'guard_name' => 'web']);
        $actorRole->givePermissionTo(['projects.view', 'projects.members.manage']);
        $memberRole = Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'name' => 'member-'.$tag, 'guard_name' => 'web']);
        $strongRole = Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id, 'name' => 'strong-'.$tag, 'guard_name' => 'web']);
        $strongRole->givePermissionTo('transactions.update');
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active']);
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $member->id, 'status' => $memberStatus]);
        app(PermissionProvider::class)->assignRole($actor, $scope, $actorRole->id);
        app(PermissionProvider::class)->assignRole($member, $scope, $memberRole->id);

        return compact('owner', 'project', 'scope', 'actor', 'member', 'memberRole', 'strongRole');
    }

    public function test_cannot_assign_a_role_with_permissions_above_the_actor(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['actor'])->patchJson('/projects/'.$f['project']->code.'/members/'.$f['member']->id,
            ['role_id' => $f['strongRole']->id])->assertUnprocessable()->assertJsonValidationErrors('role_id');
        $this->assertDatabaseHas('model_has_roles', ['role_id' => $f['memberRole']->id, 'model_id' => $f['member']->id, 'finance_scope_id' => $f['scope']->id]);
    }

    public function test_project_owner_cannot_be_removed(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['actor'])->deleteJson('/projects/'.$f['project']->code.'/members/'.$f['owner']->id)->assertUnprocessable();
    }

    public function test_cannot_assign_role_with_category_outside_actor_scope(): void
    {
        $f = $this->fixture();
        $tag = (string) Str::uuid();
        $category = Category::create(['finance_scope_id' => $f['scope']->id, 'project_id' => $f['project']->id, 'name' => $tag, 'type' => 'expense', 'is_active' => true]);
        $role = Role::create(['finance_scope_id' => $f['scope']->id, 'project_id' => $f['project']->id, 'name' => 'category-'.$tag, 'guard_name' => 'web']);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $this->actingAs($f['actor'])->patchJson('/projects/'.$f['project']->code.'/members/'.$f['member']->id,
            ['role_id' => $role->id])->assertUnprocessable()->assertJsonValidationErrors('role_id');
        $this->assertDatabaseHas('model_has_roles', ['role_id' => $f['memberRole']->id, 'model_id' => $f['member']->id, 'finance_scope_id' => $f['scope']->id]);
    }

    public function test_removed_member_with_stale_role_is_not_mutated(): void
    {
        $f = $this->fixture('removed');
        $this->actingAs($f['actor'])->get('/projects/'.$f['project']->code.'/members')
            ->assertOk()->assertDontSee($f['member']->email);
        $this->actingAs($f['actor'])->patchJson('/projects/'.$f['project']->code.'/members/'.$f['member']->id,
            ['role_id' => $f['memberRole']->id])->assertNotFound();
        $this->assertDatabaseHas('model_has_roles', ['role_id' => $f['memberRole']->id, 'model_id' => $f['member']->id, 'finance_scope_id' => $f['scope']->id]);
    }

    public function test_manager_can_replace_member_role_within_scope(): void
    {
        $f = $this->fixture();
        $tag = (string) Str::uuid();
        $role = Role::create(['finance_scope_id' => $f['scope']->id, 'project_id' => $f['project']->id, 'name' => 'replacement-'.$tag, 'guard_name' => 'web']);

        $this->actingAs($f['actor'])->patch('/projects/'.$f['project']->code.'/members/'.$f['member']->id, ['role_id' => $role->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $f['scope']->id, 'user_id' => $f['member']->id, 'status' => 'active']);
        $this->assertDatabaseHas('model_has_roles', ['finance_scope_id' => $f['scope']->id, 'model_id' => $f['member']->id, 'role_id' => $role->id]);
        $this->assertDatabaseMissing('model_has_roles', ['finance_scope_id' => $f['scope']->id, 'model_id' => $f['member']->id, 'role_id' => $f['memberRole']->id]);
    }

    public function test_manager_can_remove_member_and_mark_membership_removed(): void
    {
        $f = $this->fixture();

        $this->actingAs($f['actor'])->delete('/projects/'.$f['project']->code.'/members/'.$f['member']->id)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $f['scope']->id, 'user_id' => $f['member']->id, 'status' => 'removed']);
        $this->assertDatabaseMissing('model_has_roles', ['finance_scope_id' => $f['scope']->id, 'model_id' => $f['member']->id, 'role_id' => $f['memberRole']->id]);
    }

    public function test_invitation_cannot_assign_role_above_inviter_and_sends_nothing(): void
    {
        $f = $this->fixture();
        Mail::fake();
        $email = 'not-sent-'.Str::uuid().'@example.invalid';
        try {
            app(ProjectInvitationService::class)->invite($f['project'], $email, $f['strongRole'], $f['actor']);
            $this->fail('An elevated invitation must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('role_id', $exception->errors());
        }
        $this->assertDatabaseMissing('finance_scope_invitations', ['finance_scope_id' => $f['scope']->id, 'email' => $email]);
        Mail::assertNothingOutgoing();
    }

    public function test_valid_invitation_can_be_accepted_with_active_membership(): void
    {
        $f = $this->fixture();
        Mail::fake();
        $invitee = User::factory()->create(['status' => 'active', 'email' => 'invitee-'.Str::uuid().'@example.invalid', 'email_verified_at' => now()]);
        $service = app(ProjectInvitationService::class);
        $invitation = $service->invite($f['project'], $invitee->email, $f['memberRole'], $f['actor']);
        $token = $invitation->plainToken;
        $accepted = $service->accept($token, $invitee);
        $this->assertSame('accepted', $accepted->status);
        $this->assertDatabaseHas('finance_scope_members', ['finance_scope_id' => $f['scope']->id, 'user_id' => $invitee->id, 'status' => 'active']);
        $this->assertDatabaseHas('model_has_roles', ['finance_scope_id' => $f['scope']->id, 'model_id' => $invitee->id, 'role_id' => $f['memberRole']->id]);
    }

    public function test_invitation_is_not_accepted_after_project_is_inactive(): void
    {
        $f = $this->fixture();
        Mail::fake();
        $invitee = User::factory()->create(['status' => 'active', 'email' => 'invitee-'.Str::uuid().'@example.invalid', 'email_verified_at' => now()]);
        $service = app(ProjectInvitationService::class);
        $invitation = $service->invite($f['project'], $invitee->email, $f['memberRole'], $f['actor']);
        $token = $invitation->plainToken;
        $f['scope']->update(['status' => 'paused']);
        try {
            $service->accept($token, $invitee);
            $this->fail('Inactive Project must not accept invitations.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('invitation', $exception->errors());
            $this->assertSame(__('lang.project_invitation_scope_unavailable'), $exception->errors()['invitation'][0]);
        }
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertDatabaseMissing('finance_scope_members', ['finance_scope_id' => $f['scope']->id, 'user_id' => $invitee->id]);
    }

    public function test_removed_manager_cannot_resend_or_revoke_project_invitation(): void
    {
        $f = $this->fixture();
        Mail::fake();
        $service = app(ProjectInvitationService::class);
        $invitation = $service->invite($f['project'], 'invited-'.Str::uuid().'@example.invalid', $f['memberRole'], $f['actor']);
        FinanceScopeMember::query()->where('finance_scope_id', $f['scope']->id)->where('user_id', $f['actor']->id)->update(['status' => 'removed']);

        foreach (['resend', 'revoke'] as $action) {
            try {
                $service->{$action}($invitation, $f['actor']);
                $this->fail('Removed manager must not manage invitations.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertSame('pending', $invitation->fresh()->status);
    }

    public function test_accept_does_not_replace_a_member_who_joined_after_invitation(): void
    {
        $f = $this->fixture();
        Mail::fake();
        $guest = User::factory()->create(['status' => 'active']);
        $service = app(ProjectInvitationService::class);
        $invitation = $service->invite($f['project'], $guest->email, $f['memberRole'], $f['actor']);
        $token = $invitation->plainToken;
        FinanceScopeMember::create(['finance_scope_id' => $f['scope']->id, 'user_id' => $guest->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($guest, $f['scope'], $f['strongRole']->id);

        try {
            $service->accept($token, $guest);
            $this->fail('Existing membership must not be replaced.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invitation', $exception->errors());
        }
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertDatabaseHas('model_has_roles', ['finance_scope_id' => $f['scope']->id, 'model_id' => $guest->id, 'role_id' => $f['strongRole']->id]);
    }

    public function test_project_owner_can_rename_and_archive_without_system_permission(): void
    {
        $f = $this->fixture();
        $ownerRole = Role::create(['finance_scope_id' => $f['scope']->id, 'project_id' => $f['project']->id, 'name' => 'lifecycle-owner', 'guard_name' => 'web']);
        $ownerRole->givePermissionTo(['projects.view', 'projects.update']);
        FinanceScopeMember::create(['finance_scope_id' => $f['scope']->id, 'user_id' => $f['owner']->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($f['owner'], $f['scope'], $ownerRole->id);
        $name = 'Tên project đã đổi';
        $this->actingAs($f['owner'])->get('/projects')->assertOk()->assertInertia(fn ($page) => $page
            ->where('projects.0.id', $f['project']->id)->where('projects.0.can_update', true));

        $this->patch('/projects/'.$f['project']->code, [
            'name' => $name, 'code' => $f['project']->code, 'status' => 'archived',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($name, $f['project']->fresh()->name);
        $this->assertSame('archived', $f['scope']->fresh()->status);
    }

    public function test_removed_project_member_cannot_update_project(): void
    {
        $f = $this->fixture('removed');
        $f['memberRole']->givePermissionTo('projects.update');
        $this->actingAs($f['member'])->patchJson('/projects/'.$f['project']->code, [
            'name' => 'Forbidden rename', 'code' => $f['project']->code, 'status' => 'active',
        ])->assertForbidden();
        $this->assertNotSame('Forbidden rename', $f['project']->fresh()->name);
    }

    public function test_archived_project_keeps_history_but_rejects_a_new_transaction(): void
    {
        $f = $this->fixture();
        $role = Role::create(['finance_scope_id' => $f['scope']->id, 'project_id' => $f['project']->id, 'name' => 'history-owner', 'guard_name' => 'web']);
        $role->givePermissionTo(['projects.view', 'projects.update', 'transactions.view', 'transactions.create']);
        FinanceScopeMember::create(['finance_scope_id' => $f['scope']->id, 'user_id' => $f['owner']->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($f['owner'], $f['scope'], $role->id);
        $account = Account::create(['finance_scope_id' => $f['scope']->id, 'project_id' => $f['project']->id, 'created_by_user_id' => $f['owner']->id,
            'name' => 'Cash', 'currency' => 'VND', 'opening_balance' => '0', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $f['scope']->id, 'project_id' => $f['project']->id, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $f['scope']->id, 'project_id' => $f['project']->id, 'category_id' => $category->id,
            'name' => 'Leaf', 'depth' => 1, 'path' => '/pending/', 'is_active' => true]);
        $leaf->update(['path' => '/'.$leaf->id.'/']);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $entry = Transaction::recordForCurrency('VND', ['finance_scope_id' => $f['scope']->id, 'project_id' => $f['project']->id,
            'created_by_user_id' => $f['owner']->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'project_sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled', 'name' => 'Historical entry',
            'amount' => '1000', 'transaction_date' => '2026-11-20']);

        $this->actingAs($f['owner'])->patch('/projects/'.$f['project']->code, [
            'name' => 'Archived project', 'code' => $f['project']->code, 'status' => 'archived',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $url = '/projects/'.$f['project']->code.'/transactions';
        $this->get($url)->assertOk()->assertSee('Historical entry');
        $this->postJson($url, ['account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'type' => 'expense', 'name' => 'Blocked entry', 'amount' => '1000', 'transaction_date' => '2026-11-20'])->assertNotFound();
        $this->assertDatabaseMissing('transactions', ['finance_scope_id' => $f['scope']->id, 'name' => 'Blocked entry']);
        $this->assertDatabaseHas('transactions', ['id' => $entry->id, 'name' => 'Historical entry']);
    }

    public function test_project_owner_can_remove_empty_project_with_scoped_permission(): void
    {
        $f = $this->fixture();
        $role = Role::create(['finance_scope_id' => $f['scope']->id, 'project_id' => $f['project']->id, 'name' => 'delete-owner', 'guard_name' => 'web']);
        $role->givePermissionTo(['projects.view', 'projects.delete']);
        FinanceScopeMember::create(['finance_scope_id' => $f['scope']->id, 'user_id' => $f['owner']->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($f['owner'], $f['scope'], $role->id);

        $this->actingAs($f['owner'])->delete('/projects/'.$f['project']->code)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted('projects', ['id' => $f['project']->id]);
        $this->assertSame('archived', $f['scope']->fresh()->status);
    }
}
