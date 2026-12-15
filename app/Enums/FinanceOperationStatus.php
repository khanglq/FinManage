<?php

namespace App\Enums;

enum FinanceOperationStatus: string
{
    case PendingConfirmation = 'pending_confirmation';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
}
