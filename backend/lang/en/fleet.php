<?php

// Fleet module messages (errors[].message in Problem Details).
return [
    'rules' => [
        'SITE_INVALIDE' => 'This site is unknown, inactive or belongs to another organisation.',
        'IMMATRICULATION_EN_DOUBLE' => 'A vehicle already has this plate number.',
        'CHASSIS_EN_DOUBLE' => 'A vehicle already has this chassis number.',
        'PERMIS_EN_DOUBLE' => 'A driver already has this licence number.',
        'UTILISATEUR_INVALIDE' => 'This account is unknown or belongs to another organisation.',
        'UTILISATEUR_DEJA_CHAUFFEUR' => 'This account is already linked to another driver.',
        'PERIODE_INVALIDE' => 'The end of the period must come after its start.',
        'VEHICULE_INVALIDE' => 'Unknown vehicle, or it belongs to another organisation.',
        'VEHICULE_HORS_SERVICE' => 'This vehicle is not available (:status).',
        'CHAUFFEUR_INVALIDE' => 'Unknown or inactive driver, or from another organisation.',
        'PERMIS_EXPIRE' => 'This driver\'s licence expires before the end of the trip.',
        'MISSION_INVALIDE' => 'This trip does not involve this vehicle.',
        'URGENCE_INVALIDE' => 'This emergency operation is unknown, closed or belongs to another organisation.',
        'RG-42_vehicle' => 'This vehicle is already assigned to a trip whose period overlaps this one.',
        'RG-42_driver' => 'This driver is already assigned to a trip whose period overlaps this one.',
        'RG-43' => 'The return odometer must be greater than or equal to the departure odometer (:km km).',
        'RG-44' => 'Documents missing or expired during the trip: :documents.',
        'ODOMETRE_DEPART' => 'The departure odometer is lower than the vehicle\'s last reading (:km km): give a reason.',
        'ODOMETRE_RECUL' => 'The odometer is lower than the last fuel record (:km km).',
    ],
    'state' => [
        'vehicle_reformed' => 'This vehicle has been retired.',
        'vehicle_status' => 'This status change is not possible: trips and maintenance manage the other statuses.',
        'vehicle_busy' => 'This vehicle is on a trip or retired.',
        'mission_not_requested' => 'Only a requested trip, not yet planned, can be planned or rejected.',
        'mission_not_cancellable' => 'A trip that has left can no longer be cancelled.',
        'mission_not_planned' => 'Only a planned trip can start.',
        'mission_not_started' => 'Only a trip in progress can be finished.',
        'mission_not_finished' => 'Only a finished trip can be closed.',
    ],
    'vehicle_status' => [
        'DISPONIBLE' => 'available', 'EN_MISSION' => 'on a trip', 'EN_MAINTENANCE' => 'under maintenance',
        'IMMOBILISE' => 'off the road', 'REFORME' => 'retired',
    ],
    'document_type' => [
        'ASSURANCE' => 'insurance', 'CONTROLE_TECHNIQUE' => 'roadworthiness test', 'VIGNETTE' => 'road tax',
        'CARTE_ROSE' => 'registration card', 'AUTORISATION' => 'authorisation',
    ],
];
