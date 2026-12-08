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
        'accounts_suspended' => ':count account(s) suspended after :days days of inactivity (RG-05).',
        'maintenance_generated' => ':count preventive maintenance ticket(s) created.',
        'it_expiry_alerts' => ':count renewal alert(s) sent (licences, contracts, warranties).',
    ],
    'workflow' => [
        'TRANCHE_INVALIDE' => 'The maximum amount must be greater than the minimum amount.',
        'CHEVAUCHEMENT' => 'This amount range overlaps the active workflow “:name”.',
        'ETAPES_REQUISES' => 'A workflow needs at least one step.',
        'ETAPE_INCONNUE' => 'This step does not belong to the workflow.',
        'ETAPE_UTILISEE' => 'Step “:name” has already been used for decisions or pending documents, so it cannot be deleted.',
        'ROLE_INCONNU' => 'Unknown approver role.',
    ],
    'users' => [
        'ACTION_SUR_SOI' => 'You cannot deactivate your own account or remove your own administrator rights.',
        'EMAIL_UTILISE' => 'This email address is already used by another account.',
        'DIRECTION_INCONNUE' => 'This department does not belong to the account\'s organisation.',
        'ROLE_INCONNU' => 'Unknown role.',
        'ROLE_DEJA_ATTRIBUE' => 'This role is already granted on this scope.',
        'PERIMETRE_REQUIS' => 'Choose the scope of the role.',
        'PERIMETRE_INCONNU' => 'This scope does not exist.',
        'PERIMETRE_HORS_ORGANISATION' => 'This scope is outside the organisations you administer.',
        'PLATEFORME_RESERVEE' => 'Only a platform administrator can grant a role on the whole platform.',
        'DATES_INVALIDES' => 'The end date must come after the start date.',
        'MOT_DE_PASSE_ACTUEL_INCORRECT' => 'The current password is incorrect.',
        'MOT_DE_PASSE_IDENTIQUE' => 'The new password must be different from the current one.',
    ],
    'modules' => [
        'MODULE_SOCLE' => 'The core module cannot be disabled: it handles sign-in and administration.',
        'MODULE_PREREQUIS' => 'Enable these modules first: :modules.',
        'MODULE_DEPENDANT' => 'First disable the modules that rely on this one: :modules.',
    ],
];
