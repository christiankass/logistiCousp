<?php

// Messages du module Stocks (champs errors[].message des Problem Details).
return [
    'insufficient' => ':product : :available disponible(s), :requested demandé(s) à l\'entrepôt :warehouse.',
    'balance_would_be_negative' => 'Cette opération rendrait le stock négatif ou entamerait du stock réservé.',
    'lot_not_available' => 'Ce lot n\'est pas disponible dans cet entrepôt (expiré, bloqué, en quarantaine ou épuisé).',
    'already_reversed' => 'Ce mouvement a déjà été annulé.',
    'cannot_reverse_reversal' => 'Une annulation ne peut pas être annulée.',
    'warehouse_inactive' => 'Cet entrepôt ou son site est inactif : il n\'accepte plus de nouvelles opérations.',
    'product_invalid' => 'Produit inconnu ou inactif.',
    'invalid_cursor' => 'Curseur de pagination invalide.',
    'rules' => [
        'RG-12' => 'Un produit périssable doit être suivi par lot.',
        'RG-13' => 'Le lot :lot expire en premier (FEFO) : indiquez le motif pour en choisir un autre.',
        'LOT_REQUIS' => 'Ce produit est suivi par lot : le numéro de lot est obligatoire.',
        'PEREMPTION_REQUISE' => 'Ce produit est périssable : la date de péremption est obligatoire.',
        'LOT_EXPIRE' => 'La date de péremption est déjà passée : ce lot ne peut pas être réceptionné.',
        'LOT_PEREMPTION_DIFFERENTE' => 'Le lot :lot existe déjà avec la date de péremption :date.',
    ],
    'inventory' => [
        'rules' => [
            'PRODUITS_REQUIS' => 'Un inventaire ciblé porte sur au moins un produit.',
            'RIEN_A_COMPTER' => 'Aucun stock à compter pour cette sélection dans cet entrepôt.',
            'LIGNE_INCONNUE' => 'Cette ligne n\'appartient pas à l\'inventaire.',
            'COMPTAGE_INCOMPLET' => ':count ligne(s) restent à compter.',
            'MOTIF_ECART' => 'Chaque écart entre le compté et le théorique doit être expliqué (3 caractères minimum).',
            'MOTIF_REQUIS' => 'Indiquez pourquoi le comptage doit être repris.',
            'VISA_FINANCIER' => 'Les écarts dépassent :threshold $US en valeur : le responsable financier doit valider cet inventaire.',
        ],
        'state' => [
            'already_open' => 'Un inventaire est déjà en cours dans cet entrepôt.',
            'not_counting' => 'Le comptage de cet inventaire est terminé.',
            'not_submitted' => 'Cet inventaire n\'est pas en attente de validation.',
            'closed' => 'Cet inventaire est déjà clôturé.',
        ],
    ],
    'transfer' => [
        'rules' => [
            'DESTINATION_INVALIDE' => 'Choisissez un entrepôt de destination actif, différent de la source.',
            'STOCK_INSUFFISANT' => ':product : seulement :available disponible(s) dans l\'entrepôt source.',
            'LOT_INSUFFISANT' => 'Le lot :lot n\'est plus disponible en quantité suffisante : annulez puis recréez le transfert.',
            'MOTIF_REQUIS' => 'Indiquez le motif du rejet.',
            'LIGNES_INCOMPLETES' => 'Indiquez la quantité reçue pour chaque ligne.',
            'MOTIF_ECART' => 'Un écart entre l\'expédié et le reçu exige un motif (perte en transit, casse…).',
        ],
        'state' => [
            'not_draft' => 'Ce transfert a déjà été soumis.',
            'not_submitted' => 'Ce transfert n\'attend pas de validation.',
            'not_validated' => 'Ce transfert doit être validé avant l\'expédition.',
            'not_shipped' => 'Ce transfert n\'est pas en transit.',
            'not_cancellable' => 'Un transfert expédié ne peut plus être annulé.',
        ],
    ],
];
