<?php

namespace Tests\Feature\Organizations;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RetiredOrganizationAccountPathsTest extends TestCase
{
    use RefreshDatabase;

    public function test_accounts_require_an_explicit_organization(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $this->authorizeDefaultOrganizationForTest($user, ['accounts.view', 'accounts.create']);
        $this->actingAs($user)->get('/accounts')->assertNotFound();
        $this->post('/accounts', [])->assertStatus(405);
    }
}
