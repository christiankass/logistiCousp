<?php

// Messages of the Logistics requests module (errors[].message in Problem Details).
return [
    'stock_changed' => 'Stock has changed since the proposal: nothing was reserved. A new proposal is attached.',
    'gap_prefix' => 'Discrepancies at receipt:',
    'rules' => [
        'RG-04' => 'No approval workflow is configured for this kind of request in your organization.',
        'RG-21' => 'The allocation does not cover the whole request. Tick “partial service” to serve only part of it.',
        'LIGNES_REQUISES' => 'Add at least one line before submitting the request.',
        'PRODUIT_INVALIDE' => 'Unknown or inactive product.',
        'PRODUIT_EN_DOUBLE' => 'This product is already on another line of the request.',
        'URGENCE_INVALIDE' => 'The emergency operation is unknown, closed or belongs to another organisation.',
        'SITE_INVALIDE' => 'The destination site is unknown, inactive or belongs to another organization.',
        'ENTREPOT_INVALIDE' => 'This warehouse is unknown, inactive or belongs to another organization.',
        'ORGANISATION_DIFFERENTE' => 'The department must belong to the same organization as the request.',
        'MOTIF_REQUIS' => 'A reason is required to reject or return a request.',
        'LIGNE_INCONNUE' => 'This line does not belong to the request.',
        'UN_ENTREPOT_PAR_LIGNE' => 'A line is served by a single warehouse.',
        'QUANTITE_SUPERIEURE_DEMANDE' => 'The granted quantity exceeds the requested quantity.',
        'RIEN_A_SERVIR' => 'No quantity is granted: reject the request instead of approving it.',
        'RECU_SUPERIEUR_EXPEDIE' => 'The received quantity exceeds the shipped quantity.',
        'MOTIF_ECART_REQUIS' => 'Give the reason for the gap between shipped and received.',
    ],
    'state' => [
        'not_draft' => 'Only a draft can be edited or submitted.',
        'not_in_validation' => 'This request is not awaiting approval.',
        'not_approved' => 'Only an approved request can move to preparation.',
        'not_in_preparation' => 'Only a request in preparation can be shipped.',
        'nothing_to_ship' => 'No active reservation: nothing to ship.',
        'not_shipped' => 'Only a shipped request can be received.',
        'not_cancellable' => 'This request can no longer be cancelled at this stage.',
        'not_closable' => 'Only a delivered or partially served request can be closed.',
        'transition' => 'This status change is not allowed.',
    ],
];
