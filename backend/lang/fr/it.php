<?php

// Messages du module Parc informatique (champs errors[].message des Problem Details).
return [
    'rules' => [
        'NOM_HOTE_EN_DOUBLE' => 'Un autre équipement de l\'organisation porte déjà ce nom d\'hôte.',
        'FOURNISSEUR_INVALIDE' => 'Fournisseur inconnu.',
        'BON_COMMANDE_INVALIDE' => 'Ce bon de commande est inconnu ou d\'une autre organisation.',
        'EQUIPEMENT_INVALIDE' => 'Choisissez du matériel informatique de la même organisation, non réformé.',
        'BENEFICIAIRE_INVALIDE' => 'Cette personne est inconnue, inactive ou d\'une autre organisation.',
        'CIBLE_LICENCE' => 'Attribuez la licence soit à un équipement, soit à une personne.',
        'POSTES_INSUFFISANTS' => 'La licence est déjà utilisée sur :used poste(s) : libérez-en avant de réduire le nombre de postes.',
        'DATES_INCOHERENTES' => 'La date de fin ne peut pas précéder la date de début.',
    ],
    'state' => [
        'license_inactive' => 'Cette licence est désactivée.',
        'license_expired' => 'Cette licence est arrivée à échéance : renouvelez-la avant de l\'attribuer.',
        'no_seat_left' => 'Tous les postes de la licence sont utilisés (:seats) : libérez-en un ou augmentez le nombre de postes.',
        'already_assigned' => 'Cette licence est déjà attribuée à cet équipement ou à cette personne.',
        'assignment_closed' => 'Cette attribution est déjà libérée.',
    ],
];
