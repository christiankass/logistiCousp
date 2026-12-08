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
    'request' => [
        'to_validate' => [
            'title' => 'Demande :number à valider',
            'body' => ':requester demande du matériel pour :destination.',
        ],
        'approved' => [
            'title' => 'Demande :number approuvée',
            'body' => 'Votre demande est approuvée ; le stock est réservé en attendant la préparation.',
        ],
        'rejected' => [
            'title' => 'Demande :number rejetée',
            'body' => 'Motif : :reason',
        ],
        'returned' => [
            'title' => 'Demande :number renvoyée pour correction',
            'body' => 'Motif : :reason. Modifiez-la puis soumettez-la de nouveau.',
        ],
        'shipped' => [
            'title' => 'Demande :number expédiée',
            'body' => 'Le matériel est en route. Confirmez la réception à l\'arrivée.',
        ],
    ],
    'it' => [
        'license_expiring' => [
            'title' => 'Licence à renouveler : :name',
            'body' => 'La licence :number (:name) arrive à échéance le :date.',
        ],
        'contract_expiring' => [
            'title' => 'Contrat à renouveler : :name',
            'body' => 'Le contrat :number (:name) arrive à échéance le :date.',
        ],
        'warranty_expiring' => [
            'title' => 'Fin de garantie : :number',
            'body' => 'La garantie de :name (:number) se termine le :date.',
        ],
    ],
    'maintenance' => [
        'assigned' => [
            'title' => 'Intervention :number affectée',
            'body' => ':target : :description',
        ],
        'resolved' => [
            'title' => 'Réparation :number à valider',
            'body' => ':target : réparation déclarée terminée par :technician.',
        ],
    ],
    'account' => [
        'suspended_inactive' => [
            'title' => 'Compte de :name suspendu',
            'body' => 'Le compte :email a été suspendu automatiquement après :days jours sans connexion (RG-05). Réactivez-le dans l\'administration des comptes si besoin.',
        ],
    ],
    'transfer' => [
        'to_validate' => [
            'title' => 'Transfert :number à valider',
            'body' => 'Transfert de stock vers :destination, en attente de votre validation.',
        ],
        'shipped' => [
            'title' => 'Transfert :number en route',
            'body' => 'Du stock arrive de :source. Réceptionnez-le et déclarez les écarts éventuels.',
        ],
        'discrepancy' => [
            'title' => 'Écart à la réception du transfert :number',
            'body' => 'Le destinataire a reçu une quantité différente de l\'expédié ; le motif est indiqué sur le transfert.',
        ],
    ],
];
