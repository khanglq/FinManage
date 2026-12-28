<?php

namespace Tests\Feature\Organizations;

use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Organizations\OrganizationLifecycleService;
use App\Services\Organizations\OrganizationProfileService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OrganizationProfileMySqlTest extends TestCase
{
    public function test_profile_waits_for_scope_lock_and_rejects_stale_version(): void
    {
        $config = config('database.connections.mysql');
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'finmanage_p01_test'
            || $config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306' || ! empty($config['url'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved MySQL test database.');
        }
        $owner = User::factory()->create(['status' => 'active']);
        $scope = FinanceScope::create(['type' => 'organization', 'name' => 'P05b lock fixture', 'code' => 'P05B-'.strtoupper((string) \Illuminate\Support\Str::uuid()),
            'owner_user_id' => $owner->id, 'status' => 'active', 'metadata' => ['profile' => ['description' => 'Original'], 'other' => 'preserved']]);
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $owner->id, 'status' => 'active']);
        $version = app(OrganizationLifecycleService::class)->version($scope);
        config(['database.connections.p05b_lock' => $config]);
        $other = DB::connection('p05b_lock');
        $other->beginTransaction();
        $other->table('finance_scopes')->where('id', $scope->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            app(OrganizationProfileService::class)->update($owner, $scope, ['description' => 'Blocked', 'version' => $version]);
            $this->fail('Profile update must wait for the scope lock.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('Lock wait timeout', $exception->getMessage());
        } finally {
            $other->rollBack();
        }
        $this->assertSame('Original', $scope->fresh()->metadata['profile']['description']);
        app(OrganizationProfileService::class)->update($owner, $scope, ['description' => 'First', 'version' => $version]);
        try {
            app(OrganizationProfileService::class)->update($owner, $scope, ['description' => 'Stale', 'version' => $version]);
            $this->fail('Stale version must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('version', $exception->errors());
        }
        $this->assertSame('First', $scope->fresh()->metadata['profile']['description']);
        $this->assertSame('preserved', $scope->fresh()->metadata['other']);
    }
}
