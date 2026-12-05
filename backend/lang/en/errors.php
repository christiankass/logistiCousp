<?php

// Problem Details titles and details (docs/06-api.md §6.1).
// The code (key) is stable; only the text depends on the language.
return [
    'VALIDATION' => ['title' => 'Invalid data', 'detail' => 'One or more fields are invalid.'],
    'NON_AUTHENTIFIE' => ['title' => 'Authentication required', 'detail' => 'Sign in to access this resource.'],
    'IDENTIFIANTS_INVALIDES' => ['title' => 'Invalid credentials', 'detail' => 'The email address or password is incorrect.'],
    'COMPTE_VERROUILLE' => ['title' => 'Account temporarily locked', 'detail' => 'Too many failed attempts. Try again in :minutes min.'],
    'COMPTE_INACTIF' => ['title' => 'Inactive account', 'detail' => 'This account is suspended or deactivated. Contact your administrator.'],
    'COMPTE_SUSPENDU_INACTIVITE' => ['title' => 'Account suspended for inactivity', 'detail' => 'This account was suspended after :days days without signing in. Ask your administrator to reactivate it.'],
    'MOT_DE_PASSE_A_CHANGER' => ['title' => 'Password change required', 'detail' => 'Choose a new password before continuing.'],
    'TOTP_REQUIS' => ['title' => 'Second factor required', 'detail' => 'Enter the code from your authenticator app.'],
    'PERMISSION' => ['title' => 'Action not allowed', 'detail' => 'Your role does not allow this action.'],
    'PERIMETRE' => ['title' => 'Outside your scope', 'detail' => 'This organization is not part of your scopes.'],
    'MODULE_INACTIF' => ['title' => 'Module disabled', 'detail' => 'This module is not enabled for your organization.'],
    'SEPARATION_TACHES' => ['title' => 'Segregation of duties', 'detail' => 'You cannot approve a document you created.'],
    'INTROUVABLE' => ['title' => 'Resource not found', 'detail' => 'The requested resource does not exist or is not accessible.'],
    'METHODE_NON_AUTORISEE' => ['title' => 'Method not allowed'],
    'CONFLIT' => ['title' => 'Conflict'],
    'VERSION' => ['title' => 'Stale version', 'detail' => 'The resource was modified in the meantime. Reload it and try again.'],
    'ETAT_INVALIDE' => ['title' => 'Action not possible in this state', 'detail' => 'This action is not possible in the current state.'],
    'STOCK_INSUFFISANT' => ['title' => 'Insufficient stock', 'detail' => 'The requested quantity exceeds the available stock.'],
    'STOCK_CHANGED' => ['title' => 'Stock has changed', 'detail' => 'Available stock changed in the meantime: nothing was reserved. Check the new proposal.'],
    'LOT_NON_DISPONIBLE' => ['title' => 'Lot not available', 'detail' => 'This lot is expired, blocked, quarantined or exhausted in this warehouse.'],
    'ENTREPOT_GELE' => ['title' => 'Warehouse frozen', 'detail' => 'A stock count is in progress: issues are suspended.'],
    'VEHICULE_INDISPONIBLE' => ['title' => 'Vehicle unavailable'],
    'DEJA_AFFECTE' => ['title' => 'Already assigned'],
    'REGLE_METIER' => ['title' => 'Business rule violated', 'detail' => 'The operation breaks a business rule.'],
    'IDEMPOTENCE_EN_COURS' => ['title' => 'Request already in progress', 'detail' => 'A request with the same idempotency key is being processed. Try again in a moment.'],
    'IDEMPOTENCE_CONFLIT' => ['title' => 'Idempotency key already used', 'detail' => 'This idempotency key was already used for a different request.'],
    'TROP_DE_REQUETES' => ['title' => 'Too many requests', 'detail' => 'Wait a moment before trying again.'],
    'SERVICE_INDISPONIBLE' => ['title' => 'Service temporarily unavailable'],
    'ERREUR_INTERNE' => ['title' => 'Internal error', 'detail' => 'An unexpected error occurred. Give the request ID to support.'],

    'idempotency' => [
        'required' => 'The :header header is required for this operation.',
        'uuid' => 'The :header header must be a UUID.',
    ],
];
