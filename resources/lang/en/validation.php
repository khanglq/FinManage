<?php

return [
    'attributes' => [
        'account_id' => 'account',
    ],
    'custom' => [
        'due_date' => [
            'required' => 'The planned transaction date is required.',
            'required_if' => 'The planned transaction date is required.',
            'date' => 'The planned transaction date must be a valid date.',
        ],
        'transaction_date' => [
            'required' => 'The transaction date is required.',
            'required_unless' => 'The transaction date is required.',
        ],
    ],
];
