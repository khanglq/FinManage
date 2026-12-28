<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\User;

/** Internal atomic slice; not a public endpoint. */
final class TimezoneChangeApplyOrganization
{
    public function __construct(private readonly TimezoneChangeApply $apply) {}

    public function confirm(string $previewId, User $actor, string $runKey): array
    {
        return $this->apply->confirm($previewId, $actor, $runKey, FinanceScopeType::Organization);
    }
}
