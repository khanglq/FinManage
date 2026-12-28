<?php

namespace Tests\Feature\Personal;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PersonalFinanceSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_settings_uses_the_signed_in_users_scope(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/personal/finance/settings')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/Settings')
                ->where('activeScope.kind', 'personal')->where('activeScope.name', __('lang.personal_finance')));
    }
}
