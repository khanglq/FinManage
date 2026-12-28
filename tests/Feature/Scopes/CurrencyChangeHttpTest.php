<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CurrencyChangeHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_preview_and_confirm_a_scope_currency_change_once(): void
    {
        config(['finmanage.currency_change_enabled' => true]);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->forceFill(['currency_code' => 'VND'])->save();
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Wallet', 'currency' => 'VND', 'opening_balance' => '100000']);
        $this->actingAs($owner);
        $this->get('/scope-settings/'.$scope->id.'/currency')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Scopes/Currency')
                ->where('scope.id', $scope->id)->where('scope.currency_code', 'VND')
                ->where('currency_options.enabled', ['VND', 'USD']));
        $preview = $this->postJson('/scope-settings/'.$scope->id.'/currency/preview',
            ['currency' => 'USD', 'rate' => '0.00004'])->assertOk()
            ->assertJsonPath('from', 'VND')->assertJsonPath('to', 'USD')
            ->assertJsonPath('counts.accounts', 1)->assertJsonMissingPath('dependency_versions')->json();
        $runKey = (string) Str::uuid();
        $payload = ['preview_id' => $preview['preview_id'], 'run_key' => $runKey];
        $other = User::factory()->create(['status' => 'active']);
        $this->actingAs($other)->postJson('/scope-settings/'.$scope->id.'/currency/confirm', $payload)->assertForbidden();
        $this->assertSame('VND', $scope->fresh()->currency_code);
        $this->actingAs($owner)->postJson('/scope-settings/'.$scope->id.'/currency/confirm', $payload)->assertOk()->assertJsonPath('currency', 'USD');
        $this->postJson('/scope-settings/'.$scope->id.'/currency/confirm', $payload)->assertOk()->assertJsonPath('currency', 'USD');
        $this->assertSame('4.000', $account->fresh()->opening_balance);
        $this->assertSame('USD', $scope->fresh()->currency_code);
    }

    public function test_preview_shows_exact_rounding_difference_for_an_account_example(): void
    {
        config(['finmanage.currency_change_enabled' => true]);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->forceFill(['currency_code' => 'USD'])->save();
        Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Rounding example', 'currency' => 'USD', 'opening_balance' => '0.010']);
        $this->actingAs($owner)->postJson('/scope-settings/'.$scope->id.'/currency/preview',
            ['currency' => 'VND', 'rate' => '50'])->assertOk()
            ->assertJsonPath('sample_accounts.0.before', '0.010')
            ->assertJsonPath('sample_accounts.0.after', '1.000')
            ->assertJsonPath('sample_accounts.0.rounding_delta', '0.500');
    }

    public function test_currency_change_is_disabled_by_default_and_denies_another_user(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        config(['finmanage.currency_change_enabled' => false]);
        $this->actingAs($owner)->postJson('/scope-settings/'.$scope->id.'/currency/preview',
            ['currency' => 'USD', 'rate' => '0.00004'])->assertNotFound();
        config(['finmanage.currency_change_enabled' => true]);
        $this->actingAs($other)->get('/scope-settings/'.$scope->id.'/currency')->assertForbidden();
        $this->actingAs($other)->postJson('/scope-settings/'.$scope->id.'/currency/preview',
            ['currency' => 'USD', 'rate' => '0.00004'])->assertForbidden();
    }

    public function test_preview_is_bound_to_its_scope_and_stale_writes_cannot_be_confirmed(): void
    {
        config(['finmanage.currency_change_enabled' => true]);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->forceFill(['currency_code' => 'VND'])->save();
        $this->actingAs($owner);
        $base = '/scope-settings/'.$scope->id.'/currency';
        $this->postJson($base.'/preview', ['currency' => 'USD', 'rate' => '0'])->assertUnprocessable();
        $preview = $this->postJson($base.'/preview', ['currency' => 'USD', 'rate' => '0.00004'])->assertOk()->json();
        $payload = ['preview_id' => $preview['preview_id'], 'run_key' => (string) Str::uuid()];
        $this->postJson('/scope-settings/'.($scope->id + 100000).'/currency/confirm', $payload)->assertForbidden();
        Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Concurrent wallet', 'currency' => 'VND', 'opening_balance' => '0']);
        $this->postJson($base.'/confirm', $payload)->assertStatus(409);
        $this->assertSame('VND', $scope->fresh()->currency_code);
    }
}
