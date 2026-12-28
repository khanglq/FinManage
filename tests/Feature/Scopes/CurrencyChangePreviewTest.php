<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\User;
use App\Services\Scopes\CurrencyChangePreview;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CurrencyChangePreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\Setting::whereNull('user_id')->where('key', 'currency_catalog')->update(['value' => [
            ['code' => 'VND', 'scale' => 0, 'enabled' => true], ['code' => 'USD', 'scale' => 2, 'enabled' => true],
        ], 'version' => 1]);
        $application = \App\Models\Setting::firstOrNew(['user_id' => null, 'key' => 'application']);
        $application->value = ['currency' => 'VND'] + ($application->value ?? []);
        $application->save();
    }

    public function test_preview_is_read_only_and_bound_to_owner_currency_and_versions(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->forceFill(['currency_code' => 'VND'])->save();
        Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Wallet', 'opening_balance' => '100000', 'currency' => 'VND']);
        $before = $scope->fresh()->getAttributes();
        $preview = app(CurrencyChangePreview::class)->inspect($scope, $owner, 'USD', '0.00004');
        $this->assertSame('VND', $preview['from']);
        $this->assertSame('USD', $preview['to']);
        $this->assertSame('0.00004', $preview['rate']);
        $this->assertSame(1, $preview['counts']['accounts']);
        $this->assertSame('4.000', $preview['sample_accounts'][0]['after']);
        $this->assertContains('conversion_not_ready', $preview['exceptions']);
        $this->assertSame($before, $scope->fresh()->getAttributes());
        $this->assertSame(0, DB::table('migration_runs')->where('scope_id', $scope->id)->where('run_type', 'currency_change')->count());
    }

    public function test_registered_preview_cannot_be_confirmed_or_reused_after_data_changes(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->forceFill(['currency_code' => 'VND'])->save();
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $preview = $registry->create($scope, $owner, 'USD', '0.00004');
        $this->assertNotEmpty($preview['preview_id']);
        $this->assertDatabaseHas('migration_runs', ['run_key' => $preview['preview_id'], 'run_type' => 'currency_preview', 'status' => 'preview']);
        try {
            $registry->readForApply($preview['preview_id'], $owner);
            $this->fail('Conversion cannot be confirmed before all monetary writers are ready.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('preview', $e->errors());
        }
        $this->assertSame('VND', $scope->fresh()->currency_code);
        try {
            app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'disabled-conversion');
            $this->fail('The production conversion engine must remain disabled.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('preview', $e->errors());
        }
        $this->assertSame(0, DB::table('migration_runs')->where('scope_id', $scope->id)->where('run_type', 'currency_change')->count());
        Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Concurrent', 'opening_balance' => '0', 'currency' => 'VND']);
        try {
            $registry->readForApply($preview['preview_id'], $owner);
            $this->fail('Changed data must invalidate the preview.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
            $this->assertSame('VND', $scope->fresh()->currency_code);
        }
    }

    public function test_preview_recheck_accepts_semantically_identical_json_key_order(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->forceFill(['currency_code' => 'VND'])->save();
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $preview = $registry->create($scope, $owner, 'USD', '0.00004');
        $row = DB::table('migration_runs')->where('run_key', $preview['preview_id'])->first();
        $data = json_decode($row->options, true, flags: JSON_THROW_ON_ERROR);
        DB::table('migration_runs')->where('id', $row->id)->update(['options' => json_encode(array_reverse($data, true), JSON_THROW_ON_ERROR)]);
        try {
            $registry->readForApply($preview['preview_id'], $owner);
            $this->fail('Conversion remains disabled until all writers are ready.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('preview', $e->errors());
        }
    }

    public function test_preview_id_cannot_be_reused_by_another_user(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->forceFill(['currency_code' => 'VND'])->save();
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $preview = $registry->create($scope, $owner, 'USD', '0.00004');
        try {
            $registry->readForApply($preview['preview_id'], $other);
            $this->fail('A preview token is bound to its actor.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame('VND', $scope->fresh()->currency_code);
        }
    }

    public function test_preview_marks_mixed_historical_currency_and_expired_preview(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->forceFill(['currency_code' => 'VND'])->save();
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Old wallet', 'currency' => 'VND', 'opening_balance' => '0']);
        DB::table('accounts')->where('id', $account->id)->update(['currency' => 'USD']);
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $preview = $registry->create($scope, $owner, 'USD', '0.00004');
        $this->assertContains('account_currency_mismatch', $preview['exceptions']);
        DB::table('migration_runs')->where('run_key', $preview['preview_id'])->update(['preview_expires_at' => now()->subMinute()]);
        try {
            $registry->readForApply($preview['preview_id'], $owner);
            $this->fail('Expired preview must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('preview', $e->errors());
        }
    }

    public function test_preview_rejects_invalid_rate_disabled_currency_and_other_users(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->forceFill(['currency_code' => 'VND'])->save();
        $service = app(CurrencyChangePreview::class);
        try {
            $service->inspect($scope, $other, 'USD', '2');
            $this->fail('Another user cannot preview financial data.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertTrue(true);
        }
        try {
            $service->inspect($scope, $owner, 'USD', '0');
            $this->fail('A zero rate must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rate', $e->errors());
        }
        app(\App\Services\Finance\CurrencyCatalog::class)->save(1, ['currency' => 'VND'], ['VND' => true, 'USD' => false]);
        try {
            $service->inspect($scope, $owner, 'USD', '2');
            $this->fail('A disabled target must not be selected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('currency', $e->errors());
        }
    }
}
