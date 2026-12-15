<?php

namespace App\Enums;

enum FinanceOperationTransactionRole: string
{
    case PersonalOutflow = 'personal_outflow';
    case TeamInflow = 'team_inflow';
}
