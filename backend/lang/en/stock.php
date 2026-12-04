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
    'inventory' => [
        'rules' => [
            'PRODUITS_REQUIS' => 'A targeted count covers at least one product.',
            'RIEN_A_COMPTER' => 'There is no stock to count for this selection in this warehouse.',
            'LIGNE_INCONNUE' => 'This line does not belong to the stock count.',
            'COMPTAGE_INCOMPLET' => ':count line(s) still to count.',
            'MOTIF_ECART' => 'Every difference between counted and expected quantities must be explained (at least 3 characters).',
            'MOTIF_REQUIS' => 'Say why the count must be redone.',
            'VISA_FINANCIER' => 'Differences exceed USD :threshold in value: the finance manager must validate this stock count.',
        ],
        'state' => [
            'already_open' => 'A stock count is already in progress in this warehouse.',
            'not_counting' => 'Counting is over for this stock count.',
            'not_submitted' => 'This stock count is not waiting for validation.',
            'closed' => 'This stock count is already closed.',
        ],
    ],
    'transfer' => [
        'rules' => [
            'DESTINATION_INVALIDE' => 'Choose an active destination warehouse, different from the source.',
            'STOCK_INSUFFISANT' => ':product: only :available available in the source warehouse.',
            'LOT_INSUFFISANT' => 'Batch :lot is no longer available in sufficient quantity: cancel and recreate the transfer.',
            'MOTIF_REQUIS' => 'Give the reason for rejecting it.',
            'LIGNES_INCOMPLETES' => 'Enter the quantity received for every line.',
            'MOTIF_ECART' => 'A difference between shipped and received quantities needs a reason (lost in transit, breakage…).',
        ],
        'state' => [
            'not_draft' => 'This transfer has already been submitted.',
            'not_submitted' => 'This transfer is not waiting for validation.',
            'not_validated' => 'This transfer must be validated before shipping.',
            'not_shipped' => 'This transfer is not in transit.',
            'not_cancellable' => 'A shipped transfer can no longer be cancelled.',
        ],
    ],
];
