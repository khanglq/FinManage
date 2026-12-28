<?php

namespace Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

final class P02UtcProbeJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $token, public int $userId) {}

    public function handle(): void
    {
        DB::connection('mysql')->table('p02_utc_worker_probe')->insert([
            'token' => $this->token,
            'occurred_datetime' => '2026-11-01 09:30:01.654321',
            'occurred_timestamp' => '2026-11-01 09:30:01.654321',
        ]);
        \App\Models\FinanceOperation::create([
            'type' => 'team_contribution', 'status' => 'pending_confirmation',
            'reference' => $this->token, 'initiated_by_user_id' => $this->userId,
            'occurred_at' => \Carbon\CarbonImmutable::parse('2026-11-01 09:30:01', 'UTC'),
        ]);
    }
}
