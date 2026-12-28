<?php

namespace App\Services\Scopes;

final class ScopeDateError
{
    public static function message(string $date, string $zone): string
    {
        try {
            if (! LocalDateAnchor::dateHasInstants($date, $zone)) {
                return __('lang.scope_date_choice_skipped_date');
            }
        } catch (\InvalidArgumentException) {
            // Preserve the existing diagnostic for invalid dates or timezone configuration.
        }

        return __('lang.scope_midnight_unresolvable', ['date' => $date, 'zone' => $zone ?: '—']);
    }
}
