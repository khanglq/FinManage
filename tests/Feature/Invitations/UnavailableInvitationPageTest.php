<?php

namespace Tests\Feature\Invitations;

use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UnavailableInvitationPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_invalid_invitation_links_are_denied_with_a_recovery_path(): void
    {
        foreach (['project-invitations', 'team-invitations'] as $prefix) {
            $this->get('/'.$prefix.'/not-a-real-token')
                ->assertStatus(403)->assertInertia(fn (Assert $page) => $page->component('Auth/InvitationUnavailable'));
        }
    }

    public function test_stale_invitation_forms_return_a_recovery_page(): void
    {
        $this->actingAs(User::factory()->create());
        foreach (['project-invitations', 'team-invitations'] as $prefix) {
            foreach (['accept', 'decline'] as $action) {
                $this->post("/{$prefix}/obsolete/{$action}")
                    ->assertForbidden()
                    ->assertInertia(fn (Assert $page) => $page->component('Auth/InvitationUnavailable'));
            }
        }
    }

    public function test_guest_declining_project_invitation_returns_to_an_accessible_workspace(): void
    {
        $guest = User::factory()->create();
        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['name' => 'Decline test', 'code' => 'DECLINE', 'created_by_user_id' => $owner->id])->refresh();
        $token = Str::random(64);
        DB::table('finance_scope_invitations')->insert([
            'finance_scope_id' => $project->finance_scope_id, 'email' => $guest->email, 'status' => 'pending',
            'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token),
            'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($guest)->post("/project-invitations/{$token}/decline")->assertRedirect('/personal/finance');
        $this->get('/personal/finance')->assertOk();
        $this->get("/projects/{$project->code}")->assertNotFound();
    }

    public function test_signed_in_wrong_account_sees_switch_account_guidance(): void
    {
        $actor = User::factory()->create(['status' => 'active']);
        $this->actingAs($actor);
        $project = \Tests\Support\ProjectFixture::create(['name' => 'Test project', 'code' => 'W02-TEST', 'created_by_user_id' => $actor->id])->refresh();
        $team = FinanceScope::create(['type' => 'team', 'name' => 'Test team', 'status' => 'active']);
        foreach (['project-invitations' => $project->finance_scope_id, 'team-invitations' => $team->id] as $prefix => $scope) {
            $token = Str::random(64);
            DB::table('finance_scope_invitations')->insert([
                'finance_scope_id' => $scope, 'email' => Str::uuid().'@example.test', 'status' => 'pending',
                'token_hash' => Hash::make($token), 'token_digest' => hash('sha256', $token),
                'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->get('/'.$prefix.'/'.$token)->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('invitation.account_mismatch', true));
        }
    }
}
