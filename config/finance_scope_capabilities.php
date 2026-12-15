<?php

return [
    'personal' => [],
    'team' => [
        'uses_rbac',
        'has_members',
        'member_contribution',
        'team_settlement',
    ],
    'organization' => [
        'uses_rbac',
        'has_members',
        'child_projects',
        'child_roll_up',
        'category_mapping',
    ],
    'project' => [
        'uses_rbac',
        'has_members',
    ],
];
