<?php

namespace App\Enums;

enum FinanceOperationType: string
{
    case TeamContribution = 'team_contribution';
    case TeamSettlementPayment = 'team_settlement_payment';
}
