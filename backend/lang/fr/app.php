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
        'it_expiry_alerts' => ':count alerte(s) de renouvellement envoyée(s) (licences, contrats, garanties).',
        'accounts_suspended' => ':count compte(s) suspendu(s) après :days jours d\'inactivité (RG-05).',
    ],
    'workflow' => [
        'TRANCHE_INVALIDE' => 'Le montant maximum doit être supérieur au montant minimum.',
        'CHEVAUCHEMENT' => 'Cette tranche de montant chevauche le circuit actif « :name ».',
        'ETAPES_REQUISES' => 'Un circuit comporte au moins une étape.',
        'ETAPE_INCONNUE' => 'Cette étape n\'appartient pas au circuit.',
        'ETAPE_UTILISEE' => 'L\'étape « :name » a déjà servi à des décisions ou des pièces en attente : elle ne peut pas être supprimée.',
        'ROLE_INCONNU' => 'Rôle valideur inconnu.',
    ],
    'users' => [
        'ACTION_SUR_SOI' => 'Vous ne pouvez ni désactiver votre propre compte ni retirer vos propres droits d\'administrateur.',
        'EMAIL_UTILISE' => 'Cette adresse e-mail est déjà utilisée par un autre compte.',
        'DIRECTION_INCONNUE' => 'Cette direction n\'appartient pas à l\'organisation du compte.',
        'ROLE_INCONNU' => 'Rôle inconnu.',
        'ROLE_DEJA_ATTRIBUE' => 'Ce rôle est déjà attribué sur ce périmètre.',
        'PERIMETRE_REQUIS' => 'Choisissez le périmètre du rôle.',
        'PERIMETRE_INCONNU' => 'Ce périmètre n\'existe pas.',
        'PERIMETRE_HORS_ORGANISATION' => 'Ce périmètre est hors des organisations que vous administrez.',
        'PLATEFORME_RESERVEE' => 'Seul un administrateur de la plateforme peut attribuer un rôle sur toute la plateforme.',
        'DATES_INVALIDES' => 'La date de fin doit suivre la date de début.',
        'MOT_DE_PASSE_ACTUEL_INCORRECT' => 'Le mot de passe actuel est incorrect.',
        'MOT_DE_PASSE_IDENTIQUE' => 'Le nouveau mot de passe doit être différent de l\'actuel.',
    ],
    'modules' => [
        'MODULE_SOCLE' => 'Le socle ne peut pas être désactivé : il porte la connexion et l\'administration.',
        'MODULE_PREREQUIS' => 'Activez d\'abord : :modules.',
        'MODULE_DEPENDANT' => 'Désactivez d\'abord les modules qui s\'appuient sur celui-ci : :modules.',
    ],
];
