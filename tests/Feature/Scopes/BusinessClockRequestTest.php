<?php

namespace Tests\Feature\Scopes;

use App\Services\Scopes\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class BusinessClockRequestTest extends TestCase
{
    public function test_one_http_request_keeps_its_business_clock_across_midnight(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 16:59:59', 'UTC'));

        Route::get('/_test/business-clock-snapshot', function () {
            $first = app(BusinessClock::class)->today('Asia/Ho_Chi_Minh');
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 17:00:00', 'UTC'));

            return response()->json([
                'before' => $first,
                'after' => app(BusinessClock::class)->today('Asia/Ho_Chi_Minh'),
                'current_wall_date' => CarbonImmutable::now('Asia/Ho_Chi_Minh')->toDateString(),
            ]);
        });

        try {
            $this->getJson('/_test/business-clock-snapshot')->assertOk()
                ->assertJsonPath('before', '2026-12-16')
                ->assertJsonPath('after', '2026-12-16')
                ->assertJsonPath('current_wall_date', '2026-12-17');
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
