<?php

return [
    // Langues de l'application : toujours le français et l'anglais (règle permanente).
    'locales' => ['fr', 'en'],
    'default_locale' => env('APP_LOCALE', 'fr'),

    'database' => [
        // Rôle PostgreSQL non propriétaire utilisé par l'API (RLS appliquée).
        'app_role' => env('DB_APP_ROLE', 'sigls_app'),
    ],

    // Mot de passe de l'administrateur du jeu de données de développement.
    'dev_admin_password' => env('SIGLS_DEV_ADMIN_PASSWORD', 'change-me-dev-only'),

    'idempotency' => [
        'header' => 'Idempotency-Key',
        'ttl_days' => 7,
    ],

    // Capacités par rôle (en attendant la matrice paramétrable, US-107).
    // « * » : tout rôle actif. Le périmètre (organisation, province, site,
    // entrepôt) est appliqué en plus par App\Modules\Core\Support\Access.
    'capabilities' => [
        'stock.read' => ['*'],
        'stock.receive' => ['ADMIN', 'RESP_LOG', 'GEST_STOCK', 'RESP_ENTREPOT'],
        'stock.issue' => ['ADMIN', 'RESP_LOG', 'GEST_STOCK', 'RESP_ENTREPOT'],
        'stock.reverse' => ['ADMIN', 'RESP_LOG', 'RESP_ENTREPOT'],
        'catalog.manage' => ['ADMIN', 'RESP_LOG'],

        // Demandes logistiques (DEM). La lecture suit le périmètre de chaque
        // rôle ; la validation suit le rôle de l'étape du circuit (RG-04).
        'request.read' => ['*'],
        'request.create' => ['DEMANDEUR', 'CHEF_SERVICE', 'RESP_LOG', 'COORD_COUSP', 'DG', 'AGENT_LOG'],
        'request.approve' => ['CHEF_SERVICE', 'RESP_LOG', 'DG', 'COORD_COUSP', 'RESP_FIN', 'RESP_ENTREPOT'],
        'request.execute' => ['GEST_STOCK', 'RESP_ENTREPOT', 'AGENT_LOG', 'RESP_LOG'],
        'request.receive' => ['DEMANDEUR', 'CHEF_SERVICE', 'AGENT_LOG'],
        'request.manage' => ['RESP_LOG', 'COORD_COUSP', 'DG'],

        // Approvisionnement (ACH). Lecture, préparation des demandes d'achat,
        // consultations et bons de commande au niveau de l'organisation ;
        // la validation des demandes d'achat suit le rôle de l'étape (RG-04) ;
        // la réception suit le périmètre de l'entrepôt de livraison.
        'purchase.read' => ['ADMIN', 'DG', 'RESP_LOG', 'RESP_FIN', 'AGENT_LOG', 'AUDITEUR', 'COORD_COUSP', 'RESP_ENTREPOT', 'GEST_STOCK'],
        'purchase.create' => ['ADMIN', 'RESP_LOG', 'AGENT_LOG'],
        'purchase.approve' => ['RESP_LOG', 'RESP_FIN', 'DG', 'COORD_COUSP'],
        'purchase.validate' => ['RESP_LOG', 'RESP_FIN', 'DG'],
        'purchase.receive' => ['ADMIN', 'RESP_LOG', 'GEST_STOCK', 'RESP_ENTREPOT'],
        'supplier.manage' => ['ADMIN', 'RESP_LOG', 'AGENT_LOG'],

        // Patrimoine (PAT). Lecture et gestion suivent le site de
        // l'équipement ; la réforme est proposée par un gestionnaire et
        // approuvée par un autre utilisateur (RG-02, RG-41).
        'asset.read' => ['*'],
        'asset.manage' => ['ADMIN', 'RESP_LOG', 'AGENT_LOG'],
        'asset.dispose' => ['RESP_LOG', 'AGENT_LOG'],
        'asset.dispose.approve' => ['DG', 'RESP_FIN', 'RESP_LOG'],
    ],

    'procurement' => [
        // RG-30 : à partir de ce montant estimé, trois offres au minimum
        // sont exigées avant d'émettre le bon de commande.
        'quotation_threshold' => (float) env('SIGLS_QUOTATION_THRESHOLD', 5000),
        'min_quotations' => 3,
        'currencies' => ['USD', 'CDF', 'EUR'],
    ],

    'requests' => [
        // Délai d'expiration d'une réservation non prélevée (RG-22).
        'reservation_ttl_hours' => (int) env('SIGLS_RESERVATION_TTL_HOURS', 168),
        'emergency_reservation_ttl_hours' => (int) env('SIGLS_EMERGENCY_RESERVATION_TTL_HOURS', 48),
        // Priorité de réservation (1 = urgence COUSP, RG-50).
        'priorities' => ['URGENCE' => 1, 'URGENTE' => 2, 'HAUTE' => 3, 'NORMALE' => 5],
    ],

    'api' => [
        'prefix' => 'api/v1',
        'organization_header' => 'X-Organization-Id',
        'errors_base_uri' => env('SIGLS_ERRORS_BASE_URI', 'https://sigls.example/errors/'),
    ],
];
