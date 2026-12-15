<?php

namespace App\Http\Middleware;

use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Services\Auth\PermissionScopeContext;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ResolveDefaultOrganizationFinanceContext
{
    public function __construct(private readonly PermissionScopeContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $scope = FinanceScope::query()->where('type', 'organization')
            ->where('code', DefaultOrganizationScopeService::CODE)->where('status', 'active')->first();
        $actor = $request->user();
        $member = $scope && $actor && $actor->status === 'active'
            && FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $actor->id)->where('status', 'active')->exists();
        abort_unless($member, 404);

        $dispatch = function (FinanceScope $current) use ($request, $next): Response {
            $request->route()->setParameter('organization', $current);
            $request->attributes->set('financeScope', $current);

            return $this->context->runForScope($current, fn (): Response => $next($request));
        };
        if ($request->isMethodSafe()) {
            return $dispatch($scope);
        }

        return DB::transaction(function () use ($request, $actor, $scope, $dispatch): Response {
            if (DB::getDriverName() === 'sqlite') {
                DB::table('finance_scopes')->where('id', $scope->id)->update(['id' => DB::raw('id')]);
            }
            $locked = FinanceScope::query()->lockForUpdate()->findOrFail($scope->id);
            $active = \App\Models\User::query()->whereKey($actor->id)->where('status', 'active')->lockForUpdate()->exists();
            $member = FinanceScopeMember::query()->where('finance_scope_id', $locked->id)->where('user_id', $actor->id)
                ->where('status', 'active')->lockForUpdate()->exists();
            abort_unless($locked->type === \App\Enums\FinanceScopeType::Organization && $locked->status === 'active' && $active && $member, 404);

            return $dispatch($locked);
        });
    }
}
