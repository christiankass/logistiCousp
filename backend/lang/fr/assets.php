<?php

// Messages du module Patrimoine (champs errors[].message des Problem Details).
return [
    'rules' => [
        'SITE_INVALIDE' => 'Ce site est inconnu, inactif ou d\'une autre organisation.',
        'MEME_SITE' => 'L\'équipement se trouve déjà sur ce site.',
        'CATEGORIE_INVALIDE' => 'Catégorie inconnue.',
        'CATEGORIE_FIGEE' => 'La catégorie fait partie du numéro d\'inventaire : elle ne peut plus être modifiée.',
        'DIRECTION_INVALIDE' => 'Cette direction est inconnue ou d\'une autre organisation.',
        'PRODUIT_INVALIDE' => 'Produit inconnu.',
        'BENEFICIAIRE_REQUIS' => 'Indiquez la personne ou la direction bénéficiaire.',
        'BENEFICIAIRE_INVALIDE' => 'Ce bénéficiaire est inconnu, inactif ou d\'une autre organisation.',
        'SERIE_EN_DOUBLE' => 'Un équipement de même marque et modèle porte déjà ce numéro de série.',
        'DATE_MISE_EN_SERVICE' => 'La mise en service ne peut pas précéder l\'acquisition.',
        'MOTIF_REQUIS' => 'Un motif est obligatoire pour rejeter la réforme.',
    ],
    'state' => [
        'not_available' => 'Cet équipement n\'est pas disponible : il est déjà affecté, en panne ou réformé (une seule affectation active).',
        'not_assigned' => 'Cet équipement n\'est pas affecté.',
        'assigned_cannot_move' => 'Enregistrez d\'abord le retour de l\'équipement avant de le transférer.',
        'reformed' => 'Cet équipement est réformé : aucune modification n\'est possible.',
        'disposal_pending' => 'Une proposition de réforme existe déjà pour cet équipement.',
        'no_disposal' => 'Aucune proposition de réforme n\'attend de décision pour cet équipement.',
        'already_down' => 'Cet équipement est déjà en panne ou en réparation.',
    ],
];
