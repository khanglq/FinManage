<?php

namespace Tests\Feature\Localization;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LanguagePreferenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_change_topbar_language_without_settings_permission(): void
    {
        $user = User::factory()->create();
        Setting::create([
            'user_id' => null,
            'key' => 'application',
            'value' => [
                'company' => 'FinManage',
                'currency' => 'VND',
                'amount_decimals' => 3,
                'date_format' => 'Y-m-d',
                'language' => 'vi',
            ],
        ]);

        $response = $this->actingAs($user)
            ->from('/dashboard')
            ->patch('/settings/language', ['language' => 'en']);

        $response
            ->assertRedirect('/dashboard')
            ->assertSessionHas('language', 'en')
            ->assertCookie('language', 'en');

        $this->assertSame(
            'vi',
            Setting::query()->whereNull('user_id')->where('key', 'application')->firstOrFail()->value['language'],
        );
    }

    public function test_guest_cannot_change_language_preference(): void
    {
        $this->patch('/settings/language', ['language' => 'en'])
            ->assertRedirect('/login');
    }
}
