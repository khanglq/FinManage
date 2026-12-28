<?php

namespace Tests\Feature\Scopes;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\P02UtcProbeJob;
use Tests\TestCase;

class MySqlUtcSessionTest extends TestCase
{
    public function test_database_session_uses_utc_and_preserves_an_instant_with_microseconds(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }

        $connection = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $connection['host']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $db = DB::connection('mysql');
        $db->statement('create temporary table p02_utc_probe (occurred_datetime datetime(6), occurred_timestamp timestamp(6))');
        $db->insert('insert into p02_utc_probe (occurred_datetime, occurred_timestamp) values (?, ?)',
            ['2026-11-01 09:30:00.123456', '2026-11-01 09:30:00.123456']);
        $row = $db->selectOne('select @@session.time_zone as zone, occurred_datetime, occurred_timestamp from p02_utc_probe');
        $this->assertSame('+00:00', $row->zone);
        $this->assertSame($row->occurred_datetime, $row->occurred_timestamp);
        $instant = CarbonImmutable::parse($row->occurred_datetime, 'UTC');
        $this->assertSame('2026-11-01 09:30:00.123456', $instant->format('Y-m-d H:i:s.u'));
        $this->assertSame('2026-11-01 01:30:00 -08:00', $instant->setTimezone('America/Los_Angeles')->format('Y-m-d H:i:s P'));

        // Exercise the framework's job dispatcher and HTTP serialization against
        // the same MySQL session, without installing a production probe route.
        Bus::dispatchSync(new P02SynchronousUtcProbe);
        Route::get('/_test/p02-utc-probe', function () {
            $value = DB::connection('mysql')->table('p02_utc_probe')->orderByDesc('occurred_datetime')->value('occurred_datetime');
            $instant = CarbonImmutable::parse($value, 'UTC');
            return response()->json(['utc' => $instant->format('Y-m-d H:i:s.u'),
                'los_angeles' => $instant->setTimezone('America/Los_Angeles')->format('Y-m-d H:i:s.u P')]);
        });
        $this->getJson('/_test/p02-utc-probe')->assertOk()
            ->assertJsonPath('utc', '2026-11-01 09:30:01.654321')
            ->assertJsonPath('los_angeles', '2026-11-01 01:30:01.654321 -08:00');
    }

    public function test_a_separate_database_queue_worker_writes_utc_for_an_http_reader(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $connection = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $connection['host']);
        $db = DB::connection('mysql');
        $this->assertSame('finmanage_p01_test', $db->selectOne('select database() as name')->name);
        $db->statement('create table if not exists p02_utc_worker_probe (token varchar(36) primary key, occurred_datetime datetime(6), occurred_timestamp timestamp(6))');
        $token = (string) Str::uuid();
        $user = \App\Models\User::factory()->create();
        $queue = 'p02-utc-'.str_replace('-', '', $token);
        config(['queue.default' => 'database', 'queue.connections.database.connection' => 'mysql']);
        Bus::dispatch((new P02UtcProbeJob($token, $user->id))->onConnection('database')->onQueue($queue));

        $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'database', '--once', '--queue='.$queue, '--sleep=0', '--tries=1'], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
            'DB_DATABASE' => 'finmanage_p01_test', 'DB_USERNAME' => getenv('DB_USERNAME') ?: 'root',
            'DB_PASSWORD' => getenv('DB_PASSWORD') ?: '', 'DB_URL' => '', 'DB_QUEUE_CONNECTION' => 'mysql',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'database',
        ], null, 40);
        $worker->run();
        $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());

        Route::get('/_test/p02-utc-worker/{token}', function (string $token) {
            $row = DB::connection('mysql')->table('p02_utc_worker_probe')->where('token', $token)->first();
            abort_unless($row && $row->occurred_datetime === $row->occurred_timestamp, 404);
            $instant = CarbonImmutable::parse($row->occurred_datetime, 'UTC');
            $operation = \App\Models\FinanceOperation::query()->where('reference', $token)->firstOrFail();
            return response()->json(['utc' => $instant->format('Y-m-d H:i:s.u'),
                'los_angeles' => $instant->setTimezone('America/Los_Angeles')->format('Y-m-d H:i:s.u P'),
                'operation_utc' => $operation->occurred_at->utc()->format('Y-m-d H:i:s'),
                'operation_los_angeles' => $operation->occurred_at->setTimezone('America/Los_Angeles')->format('Y-m-d H:i:s P')]);
        });
        $this->getJson('/_test/p02-utc-worker/'.$token)->assertOk()
            ->assertJsonPath('utc', '2026-11-01 09:30:01.654321')
            ->assertJsonPath('los_angeles', '2026-11-01 01:30:01.654321 -08:00')
            ->assertJsonPath('operation_utc', '2026-11-01 09:30:01')
            ->assertJsonPath('operation_los_angeles', '2026-11-01 01:30:01 -08:00');
        $column = $db->selectOne("select datetime_precision as precision_value from information_schema.columns where table_schema = database() and table_name = 'finance_operations' and column_name = 'occurred_at'");
        $this->assertSame(0, (int) $column->precision_value);
    }
}

final class P02SynchronousUtcProbe
{
    public function handle(): void
    {
        DB::connection('mysql')->table('p02_utc_probe')->insert([
            'occurred_datetime' => '2026-11-01 09:30:01.654321',
            'occurred_timestamp' => '2026-11-01 09:30:01.654321',
        ]);
    }
}
