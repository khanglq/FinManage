<?php

namespace Tests\Feature\Invitations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvitationAccessThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_anonymous_invitation_reads_share_a_separate_ip_limit(): void
    {
        config(['finmanage.identity.invitation_view_rate_per_minute' => 2]);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.81']);
        $this->get('/project-invitations/missing-a')->assertForbidden();
        $this->get('/team-invitations/missing-b')->assertForbidden();
        $this->get('/project-invitations/missing-c')->assertStatus(429);
    }

    public function test_login_attempts_have_their_own_ip_limit(): void
    {
        config(['finmanage.identity.login_rate_per_minute' => 2]);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.82']);
        $this->post('/login', ['email' => 'missing@example.test', 'password' => 'wrong'])->assertStatus(302);
        $this->post('/login', ['email' => 'missing@example.test', 'password' => 'wrong'])->assertStatus(302);
        $this->post('/login', ['email' => 'missing@example.test', 'password' => 'wrong'])->assertStatus(429);
    }
}
