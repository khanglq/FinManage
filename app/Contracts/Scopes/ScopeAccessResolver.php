<?php

namespace App\Contracts\Scopes;

use App\Models\FinanceScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

interface ScopeAccessResolver
{
    public function canAccess(User $user, FinanceScope $scope): bool;

    /**
     * @return Collection<int, FinanceScope>
     */
    public function accessibleScopes(User $user, ?string $type = null): Collection;
}
