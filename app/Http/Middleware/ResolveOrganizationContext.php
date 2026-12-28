<?php

namespace App\Http\Middleware;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Services\Auth\PermissionScopeContext;
use App\Services\Scopes\ScopeAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ResolveOrganizationContext
{
    public function __construct(private readonly PermissionScopeContext $context, private readonly ScopeAccessService $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $parameter = $request->route('organization');
        $organization = $parameter instanceof FinanceScope ? $parameter : FinanceScope::query()->find($parameter);
        $activeMember = $organization && $request->user() && $request->user()->status === 'active'
            && $organization->members()->where('user_id', $request->user()->id)->where('status', 'active')->exists();
        $ownerSettings = $organization && $request->user() && ($request->routeIs('organizations.profile.*')
            || ($request->routeIs('organizations.settings.*') && config('finmanage.organization_lifecycle_enabled', false)))
            && (int) $organization->owner_user_id === (int) $request->user()->id
            && $activeMember;
        abort_unless($organization && $organization->type === FinanceScopeType::Organization && $request->user()
            && $activeMember && ($ownerSettings || $this->access->canAccess($request->user(), $organization)), 404);
        $request->route()->setParameter('organization', $organization);
        $request->attributes->set('financeScope', $organization);

        return $this->context->runForScope($organization, fn (): Response => $next($request));
    }
}
