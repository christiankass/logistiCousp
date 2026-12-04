<?php

// Assets module messages (errors[].message in Problem Details).
return [
    'rules' => [
        'SITE_INVALIDE' => 'This site is unknown, inactive or belongs to another organisation.',
        'MEME_SITE' => 'The equipment is already at this site.',
        'CATEGORIE_INVALIDE' => 'Unknown category.',
        'CATEGORIE_FIGEE' => 'The category is part of the inventory number: it can no longer be changed.',
        'DIRECTION_INVALIDE' => 'This department is unknown or belongs to another organisation.',
        'PRODUIT_INVALIDE' => 'Unknown product.',
        'BENEFICIAIRE_REQUIS' => 'Enter the person or department receiving the equipment.',
        'BENEFICIAIRE_INVALIDE' => 'This recipient is unknown, inactive or belongs to another organisation.',
        'SERIE_EN_DOUBLE' => 'Equipment of the same brand and model already has this serial number.',
        'DATE_MISE_EN_SERVICE' => 'Commissioning cannot precede acquisition.',
        'MOTIF_REQUIS' => 'A reason is required to reject the disposal.',
    ],
    'state' => [
        'not_available' => 'This equipment is not available: it is already assigned, out of order or disposed of (only one active assignment).',
        'not_assigned' => 'This equipment is not assigned.',
        'assigned_cannot_move' => 'Record the return of the equipment before transferring it.',
        'reformed' => 'This equipment has been disposed of: no change is possible.',
        'disposal_pending' => 'A disposal proposal already exists for this equipment.',
        'no_disposal' => 'No disposal proposal is awaiting a decision for this equipment.',
        'already_down' => 'This equipment is already out of order or under repair.',
    ],
];
