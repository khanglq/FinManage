<?php

namespace App\Services\Scopes;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Check a form's settings against the current scope inside its write transaction. */
final class ScopeSettingsVersionGuard
{
    public function assertCurrent(int $scopeId, mixed $expected): void
    {
        if (DB::transactionLevel() < 1) throw new LogicException('Scope settings must be checked in a transaction.');
        $scope = DB::table('finance_scopes')->where('id', $scopeId)->lockForUpdate()->first(['settings_version']);
        if (! $scope) throw new LogicException('The scope no longer exists.');
        $current = (string) $scope->settings_version;
        if (($expected === null && $current !== '0')
            || ($expected !== null && (! is_scalar($expected) || ! preg_match('/^(0|[1-9][0-9]*)$/D', (string) $expected)
                || (string) $expected !== $current))) {
            throw ValidationException::withMessages(['scope_settings_version' => __('lang.scope_form_stale')]);
        }
    }
}
