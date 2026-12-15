<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_redirects_to_personal_finance_by_default(): void
    {
        $user = User::factory()->create([
            'password' => bcrypt('password'),
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect('/personal/finance');

        $this->assertAuthenticatedAs($user);
    }

    public function test_login_preserves_an_intended_destination(): void
    {
        $user = User::factory()->create([
            'password' => bcrypt('password'),
        ]);

        $this->withSession(['url.intended' => '/projects/123'])
            ->post('/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertRedirect('/projects/123');
    }
}
