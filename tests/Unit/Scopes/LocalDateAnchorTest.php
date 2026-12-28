<?php

namespace Tests\Unit\Scopes;

use App\Services\Scopes\LocalDateAnchor;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class LocalDateAnchorTest extends TestCase
{
    public function test_new_dates_resolve_gaps_and_folds_automatically_without_changing_the_selected_date(): void
    {
        $gap = LocalDateAnchor::fromUserDate('2018-11-04', 'America/Sao_Paulo');
        $this->assertSame('2018-11-04 03:00:00', $gap->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2018-11-04 01:00:00', $gap->inZone('America/Sao_Paulo')->format('Y-m-d H:i:s'));
        $this->assertSame('auto_local', $gap->sourceKind());
        $fold = LocalDateAnchor::fromUserDate('2020-11-01', 'America/Havana');
        $this->assertSame('2020-11-01 04:00:00', $fold->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(-14400, $fold->originOffsetSeconds());
        $normal = LocalDateAnchor::fromUserDate('2026-12-17', 'Asia/Ho_Chi_Minh');
        $this->assertSame('local_midnight', $normal->sourceKind());
        $this->expectException(\InvalidArgumentException::class);
        LocalDateAnchor::fromUserDate('2011-12-30', 'Pacific/Apia');
    }

    public function test_single_utc_bounds_reject_discontinuous_local_day(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        \App\Services\Scopes\ScopeDateRange::utcBounds('1988-10-30', '1988-10-30', 'America/St_Johns');
    }

    public function test_local_calendar_day_may_have_disjoint_utc_intervals(): void
    {
        $ranges = \App\Services\Scopes\ScopeDateRange::utcIntervals('1988-10-30', '1988-10-30', 'America/St_Johns');
        $formatted = array_map(fn ($range) => array_map(fn ($instant) => $instant?->format('Y-m-d H:i:s'), $range), $ranges);
        $this->assertSame([['1988-10-30 01:30:00', '1988-10-30 01:31:00'],
            ['1988-10-30 03:30:00', '1988-10-31 03:30:00']], $formatted);
        $from = \App\Services\Scopes\ScopeDateRange::utcIntervals('1988-10-30', null, 'America/St_Johns');
        $to = \App\Services\Scopes\ScopeDateRange::utcIntervals(null, '1988-10-29', 'America/St_Johns');
        $format = fn ($ranges) => array_map(fn ($range) => array_map(fn ($instant) => $instant?->format('Y-m-d H:i:s'), $range), $ranges);
        $this->assertSame([['1988-10-30 01:30:00', '1988-10-30 01:31:00'], ['1988-10-30 03:30:00', null]], $format($from));
        $this->assertSame([[null, '1988-10-30 01:30:00'], ['1988-10-30 01:31:00', '1988-10-30 03:30:00']], $format($to));
        $this->assertSame([], \App\Services\Scopes\ScopeDateRange::utcIntervals('2011-12-30', '2011-12-30', 'Pacific/Apia'));
    }
    public function test_report_range_includes_a_day_with_missing_or_repeated_midnight_and_handles_skipped_day(): void
    {
        [$start, $end] = \App\Services\Scopes\ScopeDateRange::utcBounds('2018-11-04', '2018-11-04', 'America/Sao_Paulo');
        $this->assertSame('2018-11-04 03:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2018-11-05 02:00:00', $end->format('Y-m-d H:i:s'));
        [$start, $end] = \App\Services\Scopes\ScopeDateRange::utcBounds('2020-11-01', '2020-11-01', 'America/Havana');
        $this->assertSame('2020-11-01 04:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2020-11-02 05:00:00', $end->format('Y-m-d H:i:s'));
        [$start, $end] = \App\Services\Scopes\ScopeDateRange::utcBounds('2011-12-30', '2011-12-30', 'Pacific/Apia');
        $this->assertSame('2011-12-30 10:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame($start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'));
    }
    public function test_date_only_is_anchored_once_and_projects_across_multiple_zones(): void
    {
        $anchor = LocalDateAnchor::fromDate('2026-12-17', 'Asia/Ho_Chi_Minh');
        $this->assertSame('2026-12-16 17:00:00.000000', $anchor->utc()->format('Y-m-d H:i:s.u'));
        $this->assertSame('2026-12-16 09:00:00 -08:00', $anchor->inZone('America/Los_Angeles')->format('Y-m-d H:i:s P'));
        $this->assertSame('2026-12-17 02:00:00 +09:00', $anchor->inZone('Asia/Tokyo')->format('Y-m-d H:i:s P'));
        $this->assertSame('2026-12-17 00:00:00 +07:00', $anchor->inZone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s P'));
        $this->assertSame(25200, $anchor->originOffsetSeconds());
        $this->assertSame('2026-12-17', $anchor->originalDate());
        $this->assertSame('Asia/Ho_Chi_Minh', $anchor->originZone());
    }

    public function test_new_york_day_boundaries_follow_dst_and_are_half_open(): void
    {
        [$springStart, $springEnd] = \App\Services\Scopes\ScopeDateRange::utcBounds('2026-03-08', '2026-03-08', 'America/New_York');
        [$autumnStart, $autumnEnd] = \App\Services\Scopes\ScopeDateRange::utcBounds('2026-11-01', '2026-11-01', 'America/New_York');
        $this->assertSame(23 * 3600, $springEnd->getTimestamp() - $springStart->getTimestamp());
        $this->assertSame(25 * 3600, $autumnEnd->getTimestamp() - $autumnStart->getTimestamp());
        $this->assertSame('2026-03-08 05:00:00', $springStart->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-09 04:00:00', $springEnd->format('Y-m-d H:i:s'));
    }

    public function test_explicit_choice_resolves_a_repeated_or_missing_midnight_without_guessing(): void
    {
        $repeated = LocalDateAnchor::candidates('2020-11-01', 'America/Havana', '00:00:00');
        $this->assertSame([-14400, -18000], array_column($repeated, 'offset_seconds'));
        $anchor = LocalDateAnchor::fromExplicit('2020-11-01', 'America/Havana', '00:00:00', -18000);
        $this->assertSame('2020-11-01 05:00:00', $anchor->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('explicit_local', $anchor->sourceKind());
        $this->assertSame([], LocalDateAnchor::candidates('2018-11-04', 'America/Sao_Paulo', '00:00:00'));
        $gap = LocalDateAnchor::fromExplicit('2018-11-04', 'America/Sao_Paulo', '01:00:00', -7200);
        $this->assertSame('2018-11-04 03:00:00', $gap->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2018-11-04', $gap->originalDate());
        try {
            LocalDateAnchor::fromExplicit('2020-11-01', 'America/Havana', '00:00:00', 0);
            $this->fail('A wrong offset must be rejected.');
        } catch (\InvalidArgumentException) {
            $this->assertTrue(true);
        }
        $this->expectException(\InvalidArgumentException::class);
        LocalDateAnchor::fromExplicit('2026-12-17', 'Asia/Ho_Chi_Minh', '01:00:00', 25200);
    }

    #[DataProvider('invalidMidnights')]
    public function test_nonexistent_or_ambiguous_midnight_is_rejected(string $date, string $zone): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LocalDateAnchor::fromDate($date, $zone);
    }

    public static function invalidMidnights(): array
    {
        return [
            'skipped' => ['2018-11-04', 'America/Sao_Paulo'],
            'repeated' => ['2020-11-01', 'America/Havana'],
            'bad date' => ['2026-02-30', 'Asia/Ho_Chi_Minh'],
            'bad zone' => ['2026-01-01', 'UTC+07:00'],
        ];
    }
}
