<?php

namespace Tests\Feature\Localization;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LoginErrorLanguageTest extends TestCase
{
    use RefreshDatabase;

    public function test_incorrect_credentials_follow_the_selected_language(): void
    {
        foreach (['vi' => 'Thông tin đăng nhập không đúng.', 'en' => 'The provided credentials are incorrect.'] as $language => $expected) {
            $this->withSession(['language' => $language])->from('/login')->post('/login', [
                'email' => 'missing@example.test', 'password' => 'wrong-password',
            ])->assertRedirect('/login')->assertSessionHasErrors(['email' => $expected]);
        }
    }

    public function test_organization_transaction_titles_follow_the_selected_language(): void
    {
        $user = \App\Models\User::factory()->create(['status' => 'active']);
        $this->authorizeDefaultOrganizationForTest($user, ['transactions.view']);
        foreach (['vi', 'en'] as $language) {
            $this->actingAs($user)->withSession(['language' => $language])->get('/organizations/default-organization/transactions?type=upcoming_income')->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('filters.type', 'upcoming_income'));
        }
    }
}
