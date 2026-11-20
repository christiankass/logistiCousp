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
];
