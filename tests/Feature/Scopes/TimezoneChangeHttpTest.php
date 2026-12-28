<?php

namespace Tests\Feature\Scopes;

use App\Models\Goal;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TimezoneChangeHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_preview_confirm_and_replay_use_the_same_instant(): void
    {
        config(['finmanage.timezone_change_enabled' => true]);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'HTTP date', 'opening_amount' => '0', 'target_amount' => '1000', 'deposit_amount' => '0', 'target_date' => '2026-12-17']);
        $url = '/scope-settings/'.$scope->id.'/timezone';
        $this->actingAs($owner)->get('/personal/finance')->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->where('activeScope.timezoneChangeAvailable', true));
        $this->actingAs($owner)->get($url)->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->component('Scopes/Timezone')->where('scope.id', $scope->id)->where('scope.business_timezone', 'Asia/Ho_Chi_Minh')
            ->has('timezone_options'));
        $preview = $this->actingAs($owner)->postJson($url.'/preview', ['timezone' => 'America/Los_Angeles'])
            ->assertOk()->assertJsonPath('from', 'Asia/Ho_Chi_Minh')->assertJsonPath('to', 'America/Los_Angeles')->json();
        $this->assertSame('2026-12-17', $goal->fresh()->target_date->toDateString());
        $payload = ['preview_id' => $preview['preview_id'], 'run_key' => (string) Str::uuid()];
        $this->postJson($url.'/confirm', $payload)->assertOk()->assertJsonPath('status', 'published');
        $this->assertSame('2026-12-16', $goal->fresh()->target_date->toDateString());
        $this->postJson($url.'/confirm', $payload)->assertOk()->assertJsonPath('status', 'published');
        $this->assertSame(1, (int) $scope->fresh()->settings_version);
    }

    public function test_timezone_endpoint_is_disabled_by_default_and_rejects_other_owners(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $url = '/scope-settings/'.$scope->id.'/timezone/preview';
        config(['finmanage.timezone_change_enabled' => false]);
        $this->actingAs($owner)->get('/scope-settings/'.$scope->id.'/timezone')->assertNotFound();
        $this->actingAs($owner)->postJson($url, ['timezone' => 'America/Los_Angeles'])->assertNotFound();
        config(['finmanage.timezone_change_enabled' => true]);
        $this->actingAs($other)->get('/scope-settings/'.$scope->id.'/timezone')->assertForbidden();
        $this->actingAs($other)->postJson($url, ['timezone' => 'America/Los_Angeles'])->assertForbidden();
    }

    public function test_confirmation_rejects_foreign_preview_and_stale_data(): void
    {
        config(['finmanage.timezone_change_enabled' => true]);
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $otherScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($other);
        $goal = Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Original', 'opening_amount' => '0', 'target_amount' => '1000', 'deposit_amount' => '0', 'target_date' => '2026-12-17']);
        $url = '/scope-settings/'.$scope->id.'/timezone';
        $preview = $this->actingAs($owner)->postJson($url.'/preview', ['timezone' => 'America/Los_Angeles'])->assertOk()->json();
        $payload = ['preview_id' => $preview['preview_id'], 'run_key' => (string) Str::uuid()];
        $this->actingAs($other)->postJson($url.'/confirm', $payload)->assertForbidden();
        $this->actingAs($owner)->postJson('/scope-settings/'.$otherScope->id.'/timezone/confirm', $payload)->assertForbidden();
        $goal->update(['name' => 'Changed']);
        $this->postJson($url.'/confirm', $payload)->assertStatus(409);
        $this->assertSame('Asia/Ho_Chi_Minh', $scope->fresh()->business_timezone);
        $this->assertSame('2026-12-17', $goal->fresh()->target_date->toDateString());
    }
}
