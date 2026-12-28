<?php

namespace App\Services\Scopes;

/** Internal Team conversion slice with reconciled settlement payments; production binding remains disabled. */
final class TeamSettlementCurrencyChangeEngine extends TeamSplitCurrencyChangeEngine
{
    protected function supportsPayments(): bool
    {
        return true;
    }
}
