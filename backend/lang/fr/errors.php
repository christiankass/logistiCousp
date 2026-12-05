<?php

// Titres et détails des erreurs Problem Details (docs/06-api.md §6.1).
// Le code (clé) est stable ; seul le texte dépend de la langue.
return [
    'VALIDATION' => ['title' => 'Données invalides', 'detail' => 'Un ou plusieurs champs sont invalides.'],
    'NON_AUTHENTIFIE' => ['title' => 'Authentification requise', 'detail' => 'Connectez-vous pour accéder à cette ressource.'],
    'IDENTIFIANTS_INVALIDES' => ['title' => 'Identifiants incorrects', 'detail' => 'L\'adresse e-mail ou le mot de passe est incorrect.'],
    'COMPTE_VERROUILLE' => ['title' => 'Compte temporairement verrouillé', 'detail' => 'Trop de tentatives échouées. Réessayez dans :minutes min.'],
    'COMPTE_INACTIF' => ['title' => 'Compte inactif', 'detail' => 'Ce compte est suspendu ou désactivé. Contactez votre administrateur.'],
    'COMPTE_SUSPENDU_INACTIVITE' => ['title' => 'Compte suspendu pour inactivité', 'detail' => 'Ce compte a été suspendu après :days jours sans connexion. Demandez à votre administrateur de le réactiver.'],
    'MOT_DE_PASSE_A_CHANGER' => ['title' => 'Mot de passe à changer', 'detail' => 'Choisissez un nouveau mot de passe avant de continuer.'],
    'TOTP_REQUIS' => ['title' => 'Second facteur requis', 'detail' => 'Saisissez le code de votre application d\'authentification.'],
    'PERMISSION' => ['title' => 'Action non autorisée', 'detail' => 'Votre rôle ne permet pas cette action.'],
    'PERIMETRE' => ['title' => 'Hors de votre périmètre', 'detail' => 'Cette organisation ne fait pas partie de vos périmètres.'],
    'MODULE_INACTIF' => ['title' => 'Module inactif', 'detail' => 'Ce module n\'est pas activé pour votre organisation.'],
    'SEPARATION_TACHES' => ['title' => 'Séparation des tâches', 'detail' => 'Vous ne pouvez pas valider une pièce que vous avez créée.'],
    'INTROUVABLE' => ['title' => 'Ressource introuvable', 'detail' => 'La ressource demandée n\'existe pas ou n\'est pas accessible.'],
    'METHODE_NON_AUTORISEE' => ['title' => 'Méthode non autorisée'],
    'CONFLIT' => ['title' => 'Conflit'],
    'VERSION' => ['title' => 'Version périmée', 'detail' => 'La ressource a été modifiée entre-temps. Rechargez-la puis réessayez.'],
    'ETAT_INVALIDE' => ['title' => 'Action impossible dans cet état', 'detail' => 'Cette action n\'est pas possible dans l\'état actuel.'],
    'STOCK_INSUFFISANT' => ['title' => 'Stock insuffisant', 'detail' => 'La quantité demandée dépasse le stock disponible.'],
    'STOCK_CHANGED' => ['title' => 'Le stock a changé', 'detail' => 'Le stock disponible a changé entre-temps : rien n\'a été réservé. Vérifiez la nouvelle proposition.'],
    'LOT_NON_DISPONIBLE' => ['title' => 'Lot non disponible', 'detail' => 'Ce lot est expiré, bloqué, en quarantaine ou épuisé dans cet entrepôt.'],
    'ENTREPOT_GELE' => ['title' => 'Entrepôt gelé', 'detail' => 'Un inventaire est en cours : les sorties sont suspendues.'],
    'VEHICULE_INDISPONIBLE' => ['title' => 'Véhicule indisponible'],
    'DEJA_AFFECTE' => ['title' => 'Déjà affecté'],
    'REGLE_METIER' => ['title' => 'Règle de gestion non respectée', 'detail' => 'L\'opération ne respecte pas une règle de gestion.'],
    'IDEMPOTENCE_EN_COURS' => ['title' => 'Requête déjà en cours', 'detail' => 'Une requête avec la même clé d\'idempotence est en cours de traitement. Réessayez dans un instant.'],
    'IDEMPOTENCE_CONFLIT' => ['title' => 'Clé d\'idempotence déjà utilisée', 'detail' => 'Cette clé d\'idempotence a déjà servi pour une requête différente.'],
    'TROP_DE_REQUETES' => ['title' => 'Trop de requêtes', 'detail' => 'Patientez un instant avant de réessayer.'],
    'SERVICE_INDISPONIBLE' => ['title' => 'Service momentanément indisponible'],
    'ERREUR_INTERNE' => ['title' => 'Erreur interne', 'detail' => 'Une erreur inattendue s\'est produite. Communiquez l\'identifiant de requête au support.'],

    'idempotency' => [
        'required' => 'L\'en-tête :header est obligatoire pour cette opération.',
        'uuid' => 'L\'en-tête :header doit être un UUID.',
    ],
];
