<?php

namespace App\Http\Middleware;

use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTeamMember
{
    public function handle(Request $request, Closure $next): Response
    {
        $team = $request->attributes->get('team') ?? $request->route('team');
        $user = $request->user();

        abort_unless($team instanceof FinanceScope && $user instanceof User, 404);

        $isActiveMember = FinanceScopeMember::query()
            ->where('finance_scope_id', $team->id)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->exists();

        abort_unless($isActiveMember, 404);

        return $next($request);
    }
}
