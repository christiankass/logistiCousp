<?php

// IT assets module messages (errors[].message in Problem Details).
return [
    'rules' => [
        'NOM_HOTE_EN_DOUBLE' => 'Another device of the organisation already uses this host name.',
        'FOURNISSEUR_INVALIDE' => 'Unknown supplier.',
        'BON_COMMANDE_INVALIDE' => 'This purchase order is unknown or belongs to another organisation.',
        'EQUIPEMENT_INVALIDE' => 'Choose IT equipment of the same organisation that has not been disposed of.',
        'BENEFICIAIRE_INVALIDE' => 'This person is unknown, inactive or belongs to another organisation.',
        'CIBLE_LICENCE' => 'Assign the licence either to a device or to a person.',
        'POSTES_INSUFFISANTS' => 'The licence is already used on :used seat(s): release some before reducing the number of seats.',
        'DATES_INCOHERENTES' => 'The end date cannot be before the start date.',
    ],
    'state' => [
        'license_inactive' => 'This licence is deactivated.',
        'license_expired' => 'This licence has expired: renew it before assigning it.',
        'no_seat_left' => 'All seats of the licence are in use (:seats): release one or increase the number of seats.',
        'already_assigned' => 'This licence is already assigned to this device or person.',
        'assignment_closed' => 'This assignment has already been released.',
    ],
];
