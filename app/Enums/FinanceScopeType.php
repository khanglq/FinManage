<?php

namespace App\Enums;

enum FinanceScopeType: string
{
    case Personal = 'personal';
    case Team = 'team';
    case Organization = 'organization';
    case Project = 'project';
}
