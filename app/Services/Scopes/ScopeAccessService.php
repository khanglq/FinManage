<?php

namespace App\Services\Scopes;

use App\Contracts\Scopes\ScopeAccessResolver;
use App\Models\FinanceScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

final class ScopeAccessService
{
    public function __construct(private readonly ScopeAccessResolver $resolver) {}

    public function canAccess(User $user, FinanceScope $scope): bool
    {
        return $this->resolver->canAccess($user, $scope);
    }

    /**
     * @return Collection<int, FinanceScope>
     */
    public function accessibleScopes(User $user, ?string $type = null): Collection
    {
        return $this->resolver->accessibleScopes($user, $type);
    }
}
