<?php

use App\Http\Middleware\EnsureProjectMember;
use App\Http\Middleware\EnsureProjectsAccess;
use App\Http\Middleware\EnsureTeamMember;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\InvalidateChangedPasswordSession;
use App\Http\Middleware\InitializePermissionContext;
use App\Http\Middleware\ResolveFinanceScopeContext;
use App\Http\Middleware\ResolveOrganizationContext;
use App\Http\Middleware\ResolvePersonalFinanceScope;
use App\Http\Middleware\ResolveProjectContext;
use App\Http\Middleware\ResolveTeamContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            InitializePermissionContext::class,
            InvalidateChangedPasswordSession::class,
            HandleInertiaRequests::class,
        ]);
        $middleware->alias([
            'permission' => PermissionMiddleware::class,
            'role' => RoleMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'finance-scope.context' => ResolveFinanceScopeContext::class,
            'organization.context' => ResolveOrganizationContext::class,
            'personal-finance.context' => ResolvePersonalFinanceScope::class,
            'project.context' => ResolveProjectContext::class,
            'project.member' => EnsureProjectMember::class,
            'projects.access' => EnsureProjectsAccess::class,
            'team.context' => ResolveTeamContext::class,
            'team.member' => EnsureTeamMember::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (AccessDeniedHttpException $exception, Request $request) {
            if (! $request->expectsJson() && $request->routeIs(
                'project-invitations.accept', 'project-invitations.decline',
                'team-invitations.accept', 'team-invitations.decline',
            )) {
                return Inertia::render('Auth/InvitationUnavailable')->toResponse($request)->setStatusCode(403);
            }
        });
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response, \Throwable $exception, Request $request) {
            $status = $response->getStatusCode();
            if ($request->expectsJson()
                || ! in_array($status, [403, 404, 419, 500, 503], true)
                || ($status === 500 && config('app.debug'))
                || $request->routeIs('project-invitations.*', 'team-invitations.*')
            ) {
                return $response;
            }

            $language = ($request->hasSession() ? $request->session()->get('language') : null)
                ?? $request->cookie('language', config('app.locale', 'vi'));

            return Inertia::render('Errors/HttpError', [
                'status' => $status,
                'language' => in_array($language, ['vi', 'en'], true) ? $language : 'vi',
                'authenticated' => $request->user() !== null,
            ])->toResponse($request)->setStatusCode($status);
        });
    })->create();
