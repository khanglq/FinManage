<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\User;

/** Atomic Personal slice used by the feature-flagged timezone change entry point. */
final class TimezoneChangeApplyPersonal
{
    public function __construct(private readonly TimezoneChangeApply $apply) {}

    public function confirm(string $previewId, User $actor, string $runKey): array
    {
        return $this->apply->confirm($previewId, $actor, $runKey, FinanceScopeType::Personal);
    }
}
