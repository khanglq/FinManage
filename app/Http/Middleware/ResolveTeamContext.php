<?php

namespace App\Http\Middleware;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Services\Auth\PermissionScopeContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTeamContext
{
    public function __construct(private readonly PermissionScopeContext $permissionScopeContext) {}

    public function handle(Request $request, Closure $next): Response
    {
        $team = $request->route('team');

        abort_unless($team instanceof FinanceScope, 404);

        $type = $team->type instanceof FinanceScopeType ? $team->type->value : (string) $team->type;

        abort_unless($type === FinanceScopeType::Team->value, 404);

        $request->attributes->set('team', $team);
        $request->attributes->set('financeScope', $team);

        return $this->permissionScopeContext->runForScope(
            $team,
            fn (): Response => $next($request),
        );
    }
}
