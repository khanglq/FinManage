<?php

namespace App\Http\Controllers\Teams\Concerns;

use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Scopes\BusinessClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

trait ReadsTeamSnapshot
{
    private function teamReadSnapshot(Request $request, FinanceScope $team, string $permission, callable $read): mixed
    {
        return DB::transaction(function () use ($request, $team, $permission, $read): mixed {
            // Team writers and conversions acquire this lock before their data locks.
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
            $actor = User::query()->whereKey($request->user()->id)->where('status', 'active')->first();
            $member = $actor && FinanceScopeMember::query()->where('finance_scope_id', $team->id)
                ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
            abort_unless($member && app(ScopedPermissionReadLock::class)->allows($actor, $team, $permission), 404);
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $team->id);
            abort_if($team->active_change_id !== null, 409, __('lang.scope_change_in_progress'));

            $active = Inertia::getShared('activeScope');
            if (is_array($active) && ($active['kind'] ?? null) === 'team' && (int) ($active['id'] ?? 0) === (int) $team->id) {
                $active['businessTimezone'] = $team->business_timezone;
                $active['writable'] = $team->status === 'active';
                $active['settingsVersion'] = (int) $team->settings_version;
                try { $active['businessToday'] = app(BusinessClock::class)->today($team->business_timezone); }
                catch (\InvalidArgumentException) { $active['businessToday'] = null; }
                Inertia::share('activeScope', $active);
                $available = Inertia::getShared('availableScopes');
                if (is_array($available) && is_array($available['active'] ?? null)
                    && ($available['active']['kind'] ?? null) === 'team' && (int) ($available['active']['id'] ?? 0) === (int) $team->id) {
                    $available['active'] = $active;
                    Inertia::share('availableScopes', $available);
                }
            }
            $request->setUserResolver(fn () => $actor);

            return $read($team);
        }, attempts: 3);
    }
}
