<?php

namespace Tests\Feature\Organizations;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RetiredOrganizationCategoryPathsTest extends TestCase
{
    use RefreshDatabase;

    public function test_categories_require_an_explicit_organization(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $this->authorizeDefaultOrganizationForTest($user, ['categories.view', 'categories.create']);
        $this->actingAs($user)->get('/categories')->assertNotFound();
        $this->post('/categories', [])->assertStatus(405);
        $this->post('/sub-categories', [])->assertStatus(405);
    }
}
