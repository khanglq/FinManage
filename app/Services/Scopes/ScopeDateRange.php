<?php

namespace App\Services\Scopes;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class ScopeDateRange
{
    /** @return list<array{?DateTimeImmutable, ?DateTimeImmutable}> Exact UTC intervals for a local date range. */
    public static function utcIntervals(?string $from, ?string $to, string $timezone): array
    {
        if ($from !== null && $to !== null && $from > $to) throw new InvalidArgumentException('Invalid local date range.');
        $utc = new DateTimeZone('UTC');
        if (! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) throw new InvalidArgumentException('Invalid IANA timezone.');
        $zone = new DateTimeZone($timezone);
        $wall = static function (?string $date) use ($utc, $timezone): ?int {
            if ($date === null) return null;
            LocalDateAnchor::candidates($date, $timezone, '00:00:00');
            return DateTimeImmutable::createFromFormat('!Y-m-d', $date, $utc)->getTimestamp();
        };
        $fromWall = $wall($from);
        $toWall = $wall($to);
        if ($toWall !== null) $toWall += 86400;
        if ($fromWall === null && $toWall === null) return [[null, null]];
        $windowStart = ($fromWall ?? $toWall) - 172800;
        $windowEnd = ($toWall ?? $fromWall) + 172800;
        $transitions = $zone->getTransitions($windowStart, $windowEnd);
        $intervals = [];
        foreach ($transitions as $index => $transition) {
            $segmentStart = $index === 0 && $fromWall === null ? null : $transition['ts'];
            $segmentEnd = $transitions[$index + 1]['ts'] ?? ($toWall === null ? null : $windowEnd);
            $localStart = $fromWall === null ? null : $fromWall - $transition['offset'];
            $localEnd = $toWall === null ? null : $toWall - $transition['offset'];
            $start = $segmentStart === null ? $localStart : ($localStart === null ? $segmentStart : max($segmentStart, $localStart));
            $end = $segmentEnd === null ? $localEnd : ($localEnd === null ? $segmentEnd : min($segmentEnd, $localEnd));
            if ($start !== null && $end !== null && $start >= $end) continue;
            $last = count($intervals) - 1;
            if ($last >= 0 && $intervals[$last][1] === $start) $intervals[$last][1] = $end;
            else $intervals[] = [$start, $end];
        }
        return array_map(static fn (array $range): array => array_map(
            static fn (?int $value): ?DateTimeImmutable => $value === null ? null : (new DateTimeImmutable('@'.$value))->setTimezone($utc), $range), $intervals);
    }

    /** Apply the union of half-open UTC intervals to a query. */
    public static function applyIntervals($query, string $column, array $intervals, bool $microseconds = true): void
    {
        if ($intervals === []) { $query->whereRaw('1 = 0'); return; }
        $format = $microseconds ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s';
        $query->where(function ($outer) use ($column, $intervals, $format): void {
            foreach ($intervals as [$start, $end]) {
                $outer->orWhere(function ($part) use ($column, $start, $end, $format): void {
                    if ($start) $part->where($column, '>=', $start->format($format));
                    if ($end) $part->where($column, '<', $end->format($format));
                });
            }
        });
    }

    /** @return array{?DateTimeImmutable, ?DateTimeImmutable} UTC half-open bounds */
    public static function utcBounds(?string $from, ?string $to, string $timezone): array
    {
        if (count(self::utcIntervals($from, $to, $timezone)) > 1) {
            throw new InvalidArgumentException('This local range requires multiple UTC intervals; use utcIntervals.');
        }
        if ($from !== null && $to !== null && $from > $to) {
            throw new InvalidArgumentException('Invalid local date range.');
        }
        $start = $from === null ? null : self::boundary($from, $timezone);
        $end = null;
        if ($to !== null) {
            $localDate = DateTimeImmutable::createFromFormat('!Y-m-d', $to, new DateTimeZone('UTC'));
            if (! $localDate || $localDate->format('Y-m-d') !== $to) {
                throw new InvalidArgumentException('Invalid local end date.');
            }
            $next = $localDate->modify('+1 day')->format('Y-m-d');
            $end = self::boundary($next, $timezone);
        }
        if ($start && $end && $start > $end) {
            throw new InvalidArgumentException('Invalid local date range.');
        }

        return [$start, $end];
    }

    /** Earliest instant at or after the local date boundary, including gaps/folds. */
    private static function boundary(string $date, string $timezone): DateTimeImmutable
    {
        LocalDateAnchor::candidates($date, $timezone, '00:00:00'); // Validate date and zone strictly.
        $utc = new DateTimeZone('UTC');
        $wall = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $utc)->getTimestamp();
        $limit = $wall + 172800;
        $transitions = (new DateTimeZone($timezone))->getTransitions($wall - 172800, $limit);
        $first = null;
        foreach ($transitions as $index => $transition) {
            $next = $transitions[$index + 1]['ts'] ?? $limit;
            $candidate = max($transition['ts'], $wall - $transition['offset']);
            if ($candidate < $next && ($first === null || $candidate < $first)) $first = $candidate;
        }
        if ($first === null) throw new InvalidArgumentException('Cannot resolve local date boundary.');
        return (new DateTimeImmutable('@'.$first))->setTimezone($utc);
    }
}
