<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class InvalidateChangedPasswordSession
{
    private const KEY = 'finmanage.password_fingerprint';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! Schema::hasTable('password_recovery_deliveries')) return $next($request);
        $user = $request->user();
        if ($user) {
            $fingerprint = $this->fingerprint($user);
            $stored = $request->session()->get(self::KEY);
            $hasReset = ! is_string($stored) && DB::table('password_recovery_deliveries')->where('user_id', $user->id)->whereNotNull('consumed_at')->exists();
            if ((is_string($stored) && ! hash_equals($fingerprint, $stored)) || ($hasReset && ! Auth::guard('web')->viaRemember())) {
                Auth::guard('web')->logoutCurrentDevice();
                Inertia::clearHistory();
                $request->session()->flash('auth_history_invalidate', true);
                return $request->expectsJson() ? response()->json(['message' => 'Unauthenticated.'], 401) : redirect()->route('login');
            }
            $request->session()->put(self::KEY, $fingerprint);
        }
        $response = $next($request);
        if (! $user && ($authenticated = $request->user())) {
            $request->session()->put(self::KEY, $this->fingerprint($authenticated));
        }
        return $response;
    }

    private function fingerprint($user): string
    {
        return hash_hmac('sha256', $user->getAuthIdentifier().'|'.$user->getAuthPassword(), (string) config('app.key'));
    }
}
