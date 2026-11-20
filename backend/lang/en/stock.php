<?php

// Inventory module messages (errors[].message in Problem Details).
return [
    'insufficient' => ':product: :available available, :requested requested at warehouse :warehouse.',
    'balance_would_be_negative' => 'This operation would make the stock negative or use reserved stock.',
    'lot_not_available' => 'This lot is not available in this warehouse (expired, blocked, quarantined or exhausted).',
    'already_reversed' => 'This movement has already been reversed.',
    'cannot_reverse_reversal' => 'A reversal cannot be reversed.',
    'warehouse_inactive' => 'This warehouse or its site is inactive: it no longer accepts new operations.',
    'product_invalid' => 'Unknown or inactive product.',
    'invalid_cursor' => 'Invalid pagination cursor.',
    'rules' => [
        'RG-12' => 'A perishable product must be tracked by lot.',
        'RG-13' => 'Lot :lot expires first (FEFO): give a reason to pick another one.',
        'LOT_REQUIS' => 'This product is tracked by lot: the lot number is required.',
        'PEREMPTION_REQUISE' => 'This product is perishable: the expiry date is required.',
        'LOT_EXPIRE' => 'The expiry date has already passed: this lot cannot be received.',
        'LOT_PEREMPTION_DIFFERENTE' => 'Lot :lot already exists with expiry date :date.',
    ],
];
