<?php

return [
    'stock_reason' => 'Pièces pour le ticket de maintenance :number',
    'rules' => [
        'BIEN_REQUIS' => 'Indiquez un équipement ou un véhicule (l\'un ou l\'autre).',
        'BIEN_REFORME' => 'Ce bien est réformé : il ne peut plus faire l\'objet de maintenance.',
        'INTERVENANT_REQUIS' => 'Désignez un technicien ou un prestataire externe.',
        'TECHNICIEN_INVALIDE' => 'Ce technicien n\'intervient pas sur le site de ce bien.',
        'PRODUIT_REQUIS' => 'Choisissez l\'article à sortir du stock.',
        'ENTREPOT_INVALIDE' => 'Cet entrepôt n\'appartient pas à l\'organisation du ticket.',
        'DESCRIPTION_REQUISE' => 'Décrivez la pièce utilisée.',
        'MOTIF_REQUIS' => 'Indiquez le motif du rejet de la réparation.',
        'INTERVALLE_REQUIS' => 'Indiquez une périodicité en jours ou en kilomètres.',
        'KM_VEHICULE' => 'Une périodicité en kilomètres ne s\'applique qu\'à un véhicule.',
    ],
    'state' => [
        'not_assignable' => 'Ce ticket ne peut plus être affecté : les travaux ont commencé.',
        'not_assigned' => 'Le ticket doit être affecté avant le début des travaux.',
        'not_in_progress' => 'Les travaux de ce ticket ne sont pas en cours.',
        'not_waiting' => 'Ce ticket n\'est pas en attente de pièces.',
        'parts_closed' => 'On ne peut plus ajouter de pièces à ce ticket.',
        'not_resolved' => 'Seul un ticket résolu peut être validé.',
        'not_cancellable' => 'Seul un ticket non commencé peut être annulé.',
        'vehicle_on_mission' => 'Le véhicule est en mission : les travaux commenceront à son retour.',
    ],
];
