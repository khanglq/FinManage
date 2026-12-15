<?php

namespace App\Http\Middleware;

use App\Services\Scopes\PersonalFinanceScopeService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolvePersonalFinanceScope
{
    public function __construct(private readonly PersonalFinanceScopeService $personalScopeService) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user, 404);

        $scope = $this->personalScopeService->getOrCreateForUser($user);

        $request->attributes->set('financeScope', $scope);
        $request->attributes->set('personalFinanceScope', $scope);

        return $next($request);
    }
}
