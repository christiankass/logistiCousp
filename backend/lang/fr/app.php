<?php

return [
    'name' => 'SIGLS',
    'description' => 'Système intégré de gestion logistique sanitaire',
    'locales' => [
        'fr' => 'Français',
        'en' => 'Anglais',
    ],
    'console' => [
        'i18n_ok' => 'Traductions complètes : :count clés en français et en anglais.',
        'idempotency_pruned' => ':count clés d\'idempotence expirées supprimées.',
        'reservations_expired' => ':count ligne(s) de demande dont la réservation a expiré (stock libéré).',
        'maintenance_generated' => ':count ticket(s) de maintenance préventive créé(s).',
    ],
];
