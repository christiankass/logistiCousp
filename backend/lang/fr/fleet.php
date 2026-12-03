<?php

// Messages du module Parc automobile (champs errors[].message des Problem Details).
return [
    'rules' => [
        'SITE_INVALIDE' => 'Ce site est inconnu, inactif ou d\'une autre organisation.',
        'IMMATRICULATION_EN_DOUBLE' => 'Un véhicule porte déjà cette immatriculation.',
        'CHASSIS_EN_DOUBLE' => 'Un véhicule porte déjà ce numéro de châssis.',
        'PERMIS_EN_DOUBLE' => 'Un chauffeur porte déjà ce numéro de permis.',
        'UTILISATEUR_INVALIDE' => 'Ce compte est inconnu ou d\'une autre organisation.',
        'UTILISATEUR_DEJA_CHAUFFEUR' => 'Ce compte est déjà rattaché à un autre chauffeur.',
        'PERIODE_INVALIDE' => 'La fin de la période doit suivre son début.',
        'VEHICULE_INVALIDE' => 'Véhicule inconnu ou d\'une autre organisation.',
        'VEHICULE_HORS_SERVICE' => 'Ce véhicule n\'est pas disponible (:status).',
        'CHAUFFEUR_INVALIDE' => 'Chauffeur inconnu, inactif ou d\'une autre organisation.',
        'PERMIS_EXPIRE' => 'Le permis de ce chauffeur expire avant la fin de la mission.',
        'MISSION_INVALIDE' => 'Cette mission ne concerne pas ce véhicule.',
        'URGENCE_INVALIDE' => 'Cette opération d\'urgence est inconnue, close ou d\'une autre organisation.',
        'RG-42_vehicle' => 'Ce véhicule est déjà affecté à une mission sur une période qui chevauche celle-ci.',
        'RG-42_driver' => 'Ce chauffeur est déjà affecté à une mission sur une période qui chevauche celle-ci.',
        'RG-43' => 'Le compteur au retour doit être supérieur ou égal au compteur de départ (:km km).',
        'RG-44' => 'Documents manquants ou expirés pendant la mission : :documents.',
        'ODOMETRE_DEPART' => 'Le compteur de départ est inférieur au dernier relevé du véhicule (:km km) : indiquez un motif.',
        'ODOMETRE_RECUL' => 'Le compteur est inférieur au dernier relevé de carburant (:km km).',
    ],
    'state' => [
        'vehicle_reformed' => 'Ce véhicule est réformé.',
        'vehicle_status' => 'Ce changement de statut n\'est pas possible : les missions et la maintenance gèrent les autres statuts.',
        'vehicle_busy' => 'Ce véhicule est en mission ou réformé.',
        'mission_not_requested' => 'Seule une mission demandée, pas encore planifiée, peut être planifiée ou rejetée.',
        'mission_not_cancellable' => 'Une mission partie ne peut plus être annulée.',
        'mission_not_planned' => 'Seule une mission planifiée peut démarrer.',
        'mission_not_started' => 'Seule une mission en cours peut être terminée.',
        'mission_not_finished' => 'Seule une mission terminée peut être clôturée.',
    ],
    'vehicle_status' => [
        'DISPONIBLE' => 'disponible', 'EN_MISSION' => 'en mission', 'EN_MAINTENANCE' => 'en maintenance',
        'IMMOBILISE' => 'immobilisé', 'REFORME' => 'réformé',
    ],
    'document_type' => [
        'ASSURANCE' => 'assurance', 'CONTROLE_TECHNIQUE' => 'contrôle technique', 'VIGNETTE' => 'vignette',
        'CARTE_ROSE' => 'carte rose', 'AUTORISATION' => 'autorisation',
    ],
];
