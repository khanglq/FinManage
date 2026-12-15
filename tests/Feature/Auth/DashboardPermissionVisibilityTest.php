<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardPermissionVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_dashboard_redirects_to_personal_finance(): void
    {
        $viewer = User::factory()->create();

        $this->actingAs($viewer)
            ->get('/dashboard')
            ->assertRedirect('/personal/finance');
    }
}
