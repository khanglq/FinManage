<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use DateTimeZone;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class BusinessTimezone
{
    /** @return list<string> */
    public function options(): array
    {
        return DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC);
    }

    public function forNewScope(?string $selected = null, ?string $parent = null): string
    {
        $default = config('finmanage.business_timezone_default');
        if (! is_string($default) || ! $this->valid($default)) {
            throw new RuntimeException('Invalid default business timezone configuration.');
        }

        if ($selected !== null && $selected !== '') {
            if (! $this->valid($selected)) {
                throw ValidationException::withMessages(['business_timezone' => __('validation.timezone', ['attribute' => 'business_timezone'])]);
            }

            return $selected;
        }

        if ($parent !== null && $parent !== '') {
            if (! $this->valid($parent)) {
                throw new RuntimeException('Parent scope has an invalid business timezone.');
            }

            return $parent;
        }

        return $default;
    }

    public function forNewProject(?string $selected, ?string $parent): string
    {
        if (($selected === null || $selected === '') && ($parent === null || ! $this->valid($parent))) {
            throw ValidationException::withMessages(['business_timezone' => __('lang.business_timezone_parent_unknown')]);
        }

        return $this->forNewScope($selected, $parent);
    }

    public function hasVerifiedLegacySource(FinanceScope $scope): bool
    {
        $provenance = $scope->metadata['timezone_provenance'] ?? null;
        return is_array($provenance) && is_string($scope->business_timezone)
            && $this->valid($scope->business_timezone)
            && ($provenance['zone'] ?? null) === $scope->business_timezone
            && ! empty($provenance['source']) && ! empty($provenance['confirmed_by_user_id'])
            && ! empty($provenance['confirmed_at']);
    }

    public function valid(string $timezone): bool
    {
        return in_array($timezone, $this->options(), true);
    }
}
