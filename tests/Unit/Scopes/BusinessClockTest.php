<?php

namespace Tests\Unit\Scopes;

use App\Services\Scopes\BusinessClock;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class BusinessClockTest extends TestCase
{
    public function test_today_uses_a_single_utc_instant_and_the_scopes_timezone(): void
    {
        $before = new BusinessClock(CarbonImmutable::parse('2026-12-16 16:59:59', 'UTC'));
        $after = new BusinessClock(CarbonImmutable::parse('2026-12-16 17:00:00', 'UTC'));
        $this->assertSame('2026-12-16', $before->today('Asia/Ho_Chi_Minh'));
        $this->assertSame('2026-12-17', $after->today('Asia/Ho_Chi_Minh'));
        $this->assertSame('2026-12-16', $after->today('America/Los_Angeles'));
        $this->assertSame('2026-12-17', $after->today('Asia/Ho_Chi_Minh'));
    }

    public function test_missing_scope_timezone_is_not_silently_guessed(): void
    {
        $clock = new BusinessClock(CarbonImmutable::parse('2026-12-16 17:00:00', 'UTC'));
        $this->expectException(\InvalidArgumentException::class);
        $clock->today(null);
    }
}
