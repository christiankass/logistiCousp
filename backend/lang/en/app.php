<?php

return [
    'name' => 'SIGLS',
    'description' => 'Integrated health logistics management system',
    'locales' => [
        'fr' => 'French',
        'en' => 'English',
    ],
    'console' => [
        'i18n_ok' => 'Translations complete: :count keys in French and English.',
        'idempotency_pruned' => ':count expired idempotency keys deleted.',
        'reservations_expired' => ':count request line(s) whose reservation expired (stock released).',
        'maintenance_generated' => ':count preventive maintenance ticket(s) created.',
    ],
    'workflow' => [
        'TRANCHE_INVALIDE' => 'The maximum amount must be greater than the minimum amount.',
        'CHEVAUCHEMENT' => 'This amount range overlaps the active workflow “:name”.',
        'ETAPES_REQUISES' => 'A workflow needs at least one step.',
        'ETAPE_INCONNUE' => 'This step does not belong to the workflow.',
        'ETAPE_UTILISEE' => 'Step “:name” has already been used for decisions or pending documents, so it cannot be deleted.',
        'ROLE_INCONNU' => 'Unknown approver role.',
    ],
];
