<?php

// Titre et corps des notifications, rendus dans la langue du destinataire.
return [
    'emergency' => [
        'opened' => [
            'title' => 'Opération d\'urgence ouverte : :code',
            'body' => ':name (:hazard, :province). Les demandes rattachées suivent le circuit court d\'urgence.',
        ],
        'preempted' => [
            'title' => 'Stock réservé repris pour l\'urgence :code',
            'body' => 'Votre demande :request a perdu sa réservation au profit de l\'opération :code (RG-50). Elle repasse en arbitrage.',
        ],
        'deployed' => [
            'title' => 'Déploiement : :code',
            'body' => 'Vous êtes déployé(e) sur l\'opération :name en tant que :role à partir du :from.',
        ],
    ],
    'shipment' => [
        'delivered' => [
            'title' => 'Expédition :number livrée',
            'body' => 'L\'expédition :number (:status) a été reçue par :receiver.',
        ],
    ],
];
