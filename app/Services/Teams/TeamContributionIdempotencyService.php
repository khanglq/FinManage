<?php

namespace App\Services\Teams;

use App\Enums\FinanceOperationType;
use App\Models\FinanceOperation;
use App\Models\User;

/** Applies the shared intent contract to contribution entry points. */
final class TeamContributionIdempotencyService
{
    public function __construct(private readonly FinanceIntentCoordinator $coordinator) {}

    public function execute(User $actor, FinanceOperationType $type, string $key, array $intent, callable $authorize, callable $create, ?callable $prepare = null, ?callable $authorizeReplay = null): FinanceOperation
    {
        return $this->coordinator->execute($actor, $type, $key, $intent, $authorize, $create, $prepare, $authorizeReplay);
    }
}
