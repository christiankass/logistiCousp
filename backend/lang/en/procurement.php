<?php

// Procurement module messages (errors[].message in Problem Details).
return [
    'rules' => [
        'RG-04' => 'No purchase request approval workflow is configured for this amount in your organization.',
        'RG-30' => 'Above the threshold, at least :min quotations are required before a supplier is chosen (:count received).',
        'RG-30_selection' => 'Above the threshold, at least :min quotations must be compared and one selected, with a reason, before the purchase order is issued.',
        'RG-31' => 'The quantity received exceeds the quantity still due (:remaining). A purchase order amendment is required.',
        'RG-31_generic' => 'The quantity received exceeds the quantity ordered.',
        'MOTIF_REQUIS' => 'A reason is required to reject or return.',
        'LIGNES_REQUISES' => 'Add at least one line.',
        'PRODUIT_INVALIDE' => 'Unknown or inactive product.',
        'PRODUIT_EN_DOUBLE' => 'This product is already on another line.',
        'DIRECTION_INVALIDE' => 'This department is unknown or belongs to another organization.',
        'FOURNISSEUR_INVALIDE' => 'Unknown or inactive supplier.',
        'OFFRE_EN_DOUBLE' => 'This supplier has already submitted a quotation for this request.',
        'OFFRE_A_RETENIR' => 'Quotations have been received: select one before issuing the purchase order.',
        'ENTREPOT_INVALIDE' => 'This delivery warehouse is unknown, inactive or belongs to another organization.',
        'LIGNE_INCONNUE' => 'This line does not belong to the document.',
        'LIGNE_EN_DOUBLE' => 'This line appears twice in the receipt.',
        'PRIX_REQUIS' => 'Enter the unit price of every ordered line.',
        'MOTIF_REFUS_REQUIS' => 'Enter the reason why the quantity was rejected.',
        'CODE_FOURNISSEUR_EN_DOUBLE' => 'This supplier code already exists.',
    ],
    'state' => [
        'not_draft' => 'Only a draft can be edited or submitted.',
        'not_in_validation' => 'This purchase request is not awaiting approval.',
        'not_cancellable' => 'This purchase request can no longer be cancelled.',
        'not_quoting' => 'Quotations are managed only on an approved purchase request, before it is ordered.',
        'not_orderable' => 'Only an approved purchase request that has not been ordered yet can produce a purchase order.',
        'po_not_to_validate' => 'This purchase order is not awaiting approval.',
        'po_not_validated' => 'Only an approved purchase order can be sent to the supplier.',
        'po_not_cancellable' => 'This purchase order can no longer be cancelled: a delivery has already been received.',
        'po_not_closable' => 'Only a partially received purchase order can be closed.',
        'po_not_receivable' => 'Only a purchase order sent to the supplier and not yet fully received can be received.',
    ],
];
