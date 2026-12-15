<?php

namespace App\Http\Middleware;

use App\Services\Auth\PermissionScopeContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InitializePermissionContext
{
    public function __construct(private readonly PermissionScopeContext $permissionScopeContext) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $this->permissionScopeContext->runSystem(fn (): Response => $next($request));
    }
}
