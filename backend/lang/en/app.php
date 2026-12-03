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
];
