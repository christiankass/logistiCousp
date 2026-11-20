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
    ],

    'api' => [
        'prefix' => 'api/v1',
        'organization_header' => 'X-Organization-Id',
        'errors_base_uri' => env('SIGLS_ERRORS_BASE_URI', 'https://sigls.example/errors/'),
    ],
];
