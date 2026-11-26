<?php

// Messages du module Approvisionnement (champs errors[].message des Problem Details).
return [
    'rules' => [
        'RG-04' => 'Aucun circuit de validation des demandes d\'achat n\'est paramétré pour ce montant dans votre organisation.',
        'RG-30' => 'Au-delà du seuil, :min offres au minimum sont exigées avant de retenir un fournisseur (:count reçue(s)).',
        'RG-30_selection' => 'Au-delà du seuil, il faut comparer au moins :min offres et en retenir une, avec un motif, avant d\'émettre le bon de commande.',
        'RG-31' => 'La quantité reçue dépasse le reste à recevoir (:remaining). Un avenant au bon de commande est nécessaire.',
        'RG-31_generic' => 'La quantité reçue dépasse la quantité commandée.',
        'MOTIF_REQUIS' => 'Un motif est obligatoire pour rejeter ou renvoyer.',
        'LIGNES_REQUISES' => 'Ajoutez au moins une ligne.',
        'PRODUIT_INVALIDE' => 'Produit inconnu ou inactif.',
        'PRODUIT_EN_DOUBLE' => 'Ce produit figure déjà sur une autre ligne.',
        'DIRECTION_INVALIDE' => 'Cette direction est inconnue ou d\'une autre organisation.',
        'FOURNISSEUR_INVALIDE' => 'Fournisseur inconnu ou inactif.',
        'OFFRE_EN_DOUBLE' => 'Ce fournisseur a déjà remis une offre pour cette demande.',
        'OFFRE_A_RETENIR' => 'Des offres ont été reçues : retenez-en une avant d\'émettre le bon de commande.',
        'ENTREPOT_INVALIDE' => 'Cet entrepôt de livraison est inconnu, inactif ou d\'une autre organisation.',
        'LIGNE_INCONNUE' => 'Cette ligne n\'appartient pas à la pièce.',
        'LIGNE_EN_DOUBLE' => 'Cette ligne figure deux fois dans la réception.',
        'PRIX_REQUIS' => 'Indiquez le prix unitaire de chaque ligne commandée.',
        'MOTIF_REFUS_REQUIS' => 'Indiquez le motif du refus de la quantité refusée.',
        'CODE_FOURNISSEUR_EN_DOUBLE' => 'Ce code fournisseur existe déjà.',
    ],
    'state' => [
        'not_draft' => 'Seul un brouillon peut être modifié ou soumis.',
        'not_in_validation' => 'Cette demande d\'achat n\'est pas en attente de validation.',
        'not_cancellable' => 'Cette demande d\'achat ne peut plus être annulée à ce stade.',
        'not_quoting' => 'Les offres ne se gèrent que sur une demande d\'achat approuvée, avant la commande.',
        'not_orderable' => 'Seule une demande d\'achat approuvée, pas encore commandée, peut donner un bon de commande.',
        'po_not_to_validate' => 'Ce bon de commande n\'est pas en attente de validation.',
        'po_not_validated' => 'Seul un bon de commande validé peut être envoyé au fournisseur.',
        'po_not_cancellable' => 'Ce bon de commande ne peut plus être annulé : une livraison a déjà été reçue.',
        'po_not_closable' => 'Seul un bon de commande partiellement reçu peut être clôturé.',
        'po_not_receivable' => 'Seul un bon de commande envoyé au fournisseur, et pas encore entièrement reçu, peut être réceptionné.',
    ],
];
