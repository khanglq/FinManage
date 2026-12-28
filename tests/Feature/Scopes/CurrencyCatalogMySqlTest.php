<?php

namespace Tests\Feature\Scopes;

use App\Services\Finance\CurrencyCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CurrencyCatalogMySqlTest extends TestCase
{
    public function test_two_admin_connections_cannot_publish_the_same_version_or_duplicate_a_global_key(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['url']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertSame('finmanage_p01_test', DB::selectOne('select database() as name')->name);

        config(['database.connections.other_admin' => $config]);
        $second = DB::connection('other_admin');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $version = (int) $second->table('settings')->whereNull('user_id')->where('key', 'currency_catalog')->value('version');
        $this->assertGreaterThan(0, $version);
        $service = app(CurrencyCatalog::class);
        $flags = ['VND' => false, 'USD' => true];
        $key = ['key' => 'catalog-race-'.Str::uuid(), 'value' => '[]'];
        DB::transaction(function () use ($service, $version, $flags, $second, $key): void {
            $service->save($version, ['currency' => 'USD'], $flags);
            DB::table('settings')->insert($key);
            foreach ([
                fn () => DB::usingConnection('other_admin', fn () => $service->save($version, ['currency' => 'VND'], null)),
                fn () => $second->table('settings')->insert($key),
            ] as $attempt) {
                try {
                    $attempt();
                    $this->fail('The second writer bypassed the first writer.');
                } catch (QueryException $e) {
                    $this->assertSame(1205, $e->errorInfo[1]);
                }
            }
        });

        $this->assertSame(1, $second->table('settings')->where('key', $key['key'])->count());
        $this->assertSame($version + 1, (int) $second->table('settings')->whereNull('user_id')->where('key', 'currency_catalog')->value('version'));
        $this->expectException(ValidationException::class);
        DB::usingConnection('other_admin', fn () => $service->save($version, ['currency' => 'VND'], null));
    }
}
