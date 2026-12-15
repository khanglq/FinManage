<?php

namespace App\Enums;

enum ScopeCapability: string
{
    case UsesRbac = 'uses_rbac';
    case HasMembers = 'has_members';
    case MemberContribution = 'member_contribution';
    case TeamSettlement = 'team_settlement';
    case ChildProjects = 'child_projects';
    case ChildRollUp = 'child_roll_up';
    case CategoryMapping = 'category_mapping';
}
