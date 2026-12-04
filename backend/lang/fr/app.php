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
    'workflow' => [
        'TRANCHE_INVALIDE' => 'Le montant maximum doit être supérieur au montant minimum.',
        'CHEVAUCHEMENT' => 'Cette tranche de montant chevauche le circuit actif « :name ».',
        'ETAPES_REQUISES' => 'Un circuit comporte au moins une étape.',
        'ETAPE_INCONNUE' => 'Cette étape n\'appartient pas au circuit.',
        'ETAPE_UTILISEE' => 'L\'étape « :name » a déjà servi à des décisions ou des pièces en attente : elle ne peut pas être supprimée.',
        'ROLE_INCONNU' => 'Rôle valideur inconnu.',
    ],
];
