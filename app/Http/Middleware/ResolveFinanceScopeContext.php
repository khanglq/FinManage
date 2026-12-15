<?php

namespace App\Http\Middleware;

use App\Models\FinanceScope;
use App\Services\Auth\PermissionScopeContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveFinanceScopeContext
{
    public function __construct(private readonly PermissionScopeContext $permissionScopeContext) {}

    public function handle(Request $request, Closure $next): Response
    {
        $scope = $request->route('financeScope')
            ?? $request->route('finance_scope')
            ?? $request->route('scope');

        abort_unless($scope instanceof FinanceScope, 404);

        $request->attributes->set('financeScope', $scope);

        return $this->permissionScopeContext->runForScope(
            $scope,
            fn (): Response => $next($request),
        );
    }
}
