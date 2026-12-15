<?php

namespace Tests\Feature\Ui;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ErrorPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_page_has_localized_theme_and_preserves_status(): void
    {
        $this->get('/does-not-exist')->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page->component('Errors/HttpError')->where('status', 404));
    }

    public function test_authenticated_missing_page_keeps_language_and_personal_home_action(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['language' => 'vi'])
            ->get('/does-not-exist')
            ->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page->component('Errors/HttpError')
                ->where('status', 404)->where('language', 'vi')->where('authenticated', true));
    }

    public function test_inertia_permission_failure_displays_themed_error(): void
    {
        $user = User::factory()->create();
        $this->authorizeDefaultOrganizationForTest($user, ['accounts.view']);
        $this->actingAs($user)
            ->withHeader('X-Inertia', 'true')
            ->post('/organizations/default-organization/accounts', [])
            ->assertForbidden()
            ->assertHeader('X-Inertia', 'true')
            ->assertJsonPath('component', 'Errors/HttpError')
            ->assertJsonPath('props.status', 403);
    }

    public function test_json_failures_keep_json_response(): void
    {
        $this->getJson('/does-not-exist')->assertNotFound()->assertJsonStructure(['message']);
    }
}
