<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HistoryProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_pages_encrypt_history_and_logout_requests_history_key_rotation(): void
    {
        $user=User::factory()->create(['status'=>'active']);
        $this->actingAs($user);
        $response=$this->get('/personal/finance');
        $response->assertOk();
        $this->assertTrue($response->viewData('page')['encryptHistory']);
        $logout=$this->post('/logout');
        $logout->assertRedirect('/login');
        $logout->assertSessionHas('inertia.clear_history',true);
        $logout->assertSessionHas('auth_history_invalidate',true);
    }
}
