<?php

declare(strict_types=1);

/*
| QA 30 Dec 2026 (B219): the names people see on the page, so a message never shows an internal name such as "agent
| name" or "down percent". The framework's own messages are kept; only these names are added.
*/
return [
    'attributes' => [
        'agent_name' => 'name', 'agent_email' => 'email', 'agent_phone' => 'phone', 'down_percent' => 'down payment', 'body' => 'words to check',
        'gci' => 'commission', 'price_cents' => 'price', 'closing_date' => 'closing date', 'contract_date' => 'contract date', 'expires_on' => 'expiry date',
        'state_code' => 'state', 'postal_code' => 'ZIP code', 'zip' => 'ZIP code', 'first_name' => 'first name', 'last_name' => 'last name',
        'option_days' => 'option days', 'earnest' => 'earnest money', 'concessions' => 'seller concessions', 'received_on' => 'date received',
        'held_by_name' => 'who holds it', 'due_on' => 'due date', 'sqft' => 'square feet', 'year_built' => 'year built', 'list_price' => 'list price',
    ],
];
