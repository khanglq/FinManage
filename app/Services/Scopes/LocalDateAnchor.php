<?php

namespace App\Services\Scopes;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** A date-only value is anchored at its original local midnight exactly once. */
final readonly class LocalDateAnchor
{
    private function __construct(
        private DateTimeImmutable $instant,
        private string $date,
        private string $zone,
        private int $offset,
        private string $sourceKind,
    ) {}

    public static function fromDate(string $date, string $zone): self
    {
        $candidates = self::candidates($date, $zone, '00:00:00');
        if (count($candidates) !== 1) {
            throw new InvalidArgumentException('Local midnight is ambiguous or does not exist.');
        }

        $candidate = reset($candidates);
        return new self(new DateTimeImmutable($candidate['instant_utc'], new DateTimeZone('UTC')),
            $date, $zone, $candidate['offset_seconds'], 'local_midnight');
    }

    /** Resolve a newly entered date without asking the user to choose a time. */
    public static function fromUserDate(string $date, string $zone): self
    {
        $midnights = self::candidates($date, $zone, '00:00:00');
        if (count($midnights) === 1) return self::fromDate($date, $zone);
        $intervals = ScopeDateRange::utcIntervals($date, $date, $zone);
        $first = $intervals[0][0] ?? null;
        if (! $first) throw new InvalidArgumentException('This local date does not exist.');
        $local = $first->setTimezone(new DateTimeZone($zone));
        return new self($first, $date, $zone, $local->getOffset(), 'auto_local');
    }

    /** @return list<array{instant_utc: string, offset_seconds: int}> */
    public static function candidates(string $date, string $zone, string $time): array
    {
        if (! in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidArgumentException('Invalid IANA timezone.');
        }
        $wall = $date.' '.$time;
        $utc = new DateTimeZone('UTC');
        $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, $utc);
        if (! $local || $local->format('Y-m-d H:i:s') !== $wall) throw new InvalidArgumentException('Invalid local date or time.');
        $tz = new DateTimeZone($zone);
        $wallSeconds = $local->getTimestamp();
        $transitions = $tz->getTransitions($wallSeconds - 172800, $wallSeconds + 172800);
        $offsets = array_unique(array_column($transitions, 'offset'));
        $candidates = [];
        foreach ($offsets as $offset) {
            $candidate = (new DateTimeImmutable('@'.($wallSeconds - $offset)))->setTimezone($tz);
            if ($candidate->format('Y-m-d H:i:s') === $wall) {
                $candidates[$candidate->getTimestamp()] = [
                    'instant_utc' => $candidate->setTimezone($utc)->format('Y-m-d H:i:s'),
                    'offset_seconds' => $candidate->getOffset(),
                ];
            }
        }
        ksort($candidates, SORT_NUMERIC);

        return array_values($candidates);
    }

    /** Whether any instant projects to this local date, including unusual full-day skips. */
    public static function dateHasInstants(string $date, string $zone): bool
    {
        // Reuse strict date and IANA validation before examining transitions.
        self::candidates($date, $zone, '00:00:00');
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'))->getTimestamp();
        $end = $start + 86400;
        $limit = $end + 172800;
        $transitions = (new DateTimeZone($zone))->getTransitions($start - 172800, $limit);
        foreach ($transitions as $index => $transition) {
            $next = $transitions[$index + 1]['ts'] ?? $limit;
            if ($transition['ts'] + $transition['offset'] < $end && $next + $transition['offset'] > $start) {
                return true;
            }
        }

        return false;
    }

    public static function fromExplicit(string $date, string $zone, string $time, int $offset): self
    {
        $midnight = self::candidates($date, $zone, '00:00:00');
        if (count($midnight) === 1 || (count($midnight) > 1 && $time !== '00:00:00')) {
            throw new InvalidArgumentException('An explicit local choice is only allowed for an unresolved midnight.');
        }
        foreach (self::candidates($date, $zone, $time) as $candidate) {
            if ($candidate['offset_seconds'] === $offset) {
                return new self(new DateTimeImmutable($candidate['instant_utc'], new DateTimeZone('UTC')),
                    $date, $zone, $offset, 'explicit_local');
            }
        }
        throw new InvalidArgumentException('The chosen local time and offset are not valid for this zone.');
    }

    public function utc(): DateTimeImmutable
    {
        return $this->instant;
    }

    public function inZone(string $zone): DateTimeImmutable
    {
        if (! in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidArgumentException('Invalid IANA timezone.');
        }

        return $this->instant->setTimezone(new DateTimeZone($zone));
    }

    public function originalDate(): string { return $this->date; }

    public function originZone(): string { return $this->zone; }

    public function originOffsetSeconds(): int { return $this->offset; }

    public function sourceKind(): string { return $this->sourceKind; }
}
