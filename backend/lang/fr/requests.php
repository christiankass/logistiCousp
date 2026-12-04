<?php

// Messages du module Demandes logistiques (champs errors[].message des Problem Details).
return [
    'stock_changed' => 'Le stock a changé depuis la proposition : rien n\'a été réservé. Une nouvelle proposition est jointe.',
    'gap_prefix' => 'Écarts à la réception :',
    'rules' => [
        'RG-04' => 'Aucun circuit de validation n\'est paramétré pour ce type de demande dans votre organisation.',
        'RG-21' => 'L\'allocation ne couvre pas toute la demande. Cochez « service partiel » pour servir une partie seulement.',
        'LIGNES_REQUISES' => 'Ajoutez au moins une ligne avant de soumettre la demande.',
        'PRODUIT_INVALIDE' => 'Produit inconnu ou inactif.',
        'PRODUIT_EN_DOUBLE' => 'Ce produit figure déjà sur une autre ligne de la demande.',
        'URGENCE_INVALIDE' => 'L\'opération d\'urgence est inconnue, close ou d\'une autre organisation.',
        'SITE_INVALIDE' => 'Le site de destination est inconnu, inactif ou d\'une autre organisation.',
        'ENTREPOT_INVALIDE' => 'Cet entrepôt est inconnu, inactif ou d\'une autre organisation.',
        'ORGANISATION_DIFFERENTE' => 'La direction doit appartenir à la même organisation que la demande.',
        'MOTIF_REQUIS' => 'Un motif est obligatoire pour rejeter ou renvoyer une demande.',
        'LIGNE_INCONNUE' => 'Cette ligne n\'appartient pas à la demande.',
        'UN_ENTREPOT_PAR_LIGNE' => 'Une ligne est servie par un seul entrepôt.',
        'QUANTITE_SUPERIEURE_DEMANDE' => 'La quantité accordée dépasse la quantité demandée.',
        'RIEN_A_SERVIR' => 'Aucune quantité n\'est accordée : rejetez la demande plutôt que de l\'approuver.',
        'RECU_SUPERIEUR_EXPEDIE' => 'La quantité reçue dépasse la quantité expédiée.',
        'MOTIF_ECART_REQUIS' => 'Indiquez le motif de l\'écart entre l\'expédié et le reçu.',
    ],
    'state' => [
        'not_draft' => 'Seul un brouillon peut être modifié ou soumis.',
        'not_in_validation' => 'Cette demande n\'est pas en attente de validation.',
        'not_approved' => 'Seule une demande approuvée peut passer en préparation.',
        'not_in_preparation' => 'Seule une demande en préparation peut être expédiée.',
        'nothing_to_ship' => 'Aucune réservation active : rien à expédier.',
        'not_shipped' => 'Seule une demande expédiée peut être réceptionnée.',
        'not_cancellable' => 'Cette demande ne peut plus être annulée à ce stade.',
        'not_closable' => 'Seule une demande livrée ou partiellement servie peut être clôturée.',
        'transition' => 'Ce changement de statut n\'est pas autorisé.',
    ],
];
