<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Projects\ProjectAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureProjectsAccess
{
    public function __construct(private readonly ProjectAccessService $projectAccessService) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User, 404);
        abort_unless($this->projectAccessService->canOpenIndex($user), 404);

        return $next($request);
    }
}
