<?php

namespace App\Services\Scopes;

use Carbon\CarbonImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** A single UTC clock snapshot for one request or queue-job lifecycle. */
final readonly class BusinessClock
{
    public function __construct(private CarbonImmutable $instant) {}

    public function today(?string $timezone): string
    {
        return $this->localInstant($timezone)->toDateString();
    }

    public function localInstant(?string $timezone): CarbonImmutable
    {
        if (! is_string($timezone) || ! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidArgumentException('A valid business timezone is required for the scope.');
        }

        return $this->instant->setTimezone($timezone);
    }
}
