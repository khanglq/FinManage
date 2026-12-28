<?php

namespace Tests\Feature\Scopes;

use App\Models\FinanceScope;
use App\Models\User;
use App\Services\Scopes\ScopeCreationRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ScopeCreationRequestMySqlTest extends TestCase
{
    public function test_concurrent_request_waits_and_reuses_the_committed_result(): void
    {
        $config = config('database.connections.mysql');
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'finmanage_p01_test'
            || $config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306' || ! empty($config['url'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }

        $actor = User::factory()->create(['status' => 'active']);
        $scope = FinanceScope::create(['type' => 'team', 'name' => 'P11 creation lock', 'status' => 'active', 'owner_user_id' => $actor->id]);
        $key = (string) Str::uuid();
        $payload = ['name' => 'P11 creation lock'];
        config(['database.connections.p11_creation_lock' => $config]);
        $other = DB::connection('p11_creation_lock');
        $other->beginTransaction();
        $other->table('scope_creation_requests')->insert([
            'user_id' => $actor->id, 'scope_type' => 'team', 'request_key' => $key,
            'payload_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            'finance_scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            app(ScopeCreationRequest::class)->run($actor, 'team', $key, $payload, fn () => $this->fail('Must wait for the first request.'));
            $this->fail('Concurrent request should wait for the first transaction.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('Lock wait timeout', $exception->getMessage());
        } finally {
            $other->commit();
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }

        $actual = app(ScopeCreationRequest::class)->run($actor, 'team', $key, $payload, fn () => $this->fail('Must reuse the committed scope.'));
        $this->assertSame($scope->id, $actual->id);
        $this->assertSame(1, DB::table('scope_creation_requests')->where('user_id', $actor->id)->where('request_key', $key)->count());
    }
}
