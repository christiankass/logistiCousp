<?php

return [
    // Langues de l'application : toujours le français et l'anglais (règle permanente).
    'locales' => ['fr', 'en'],
    'default_locale' => env('APP_LOCALE', 'fr'),

    'database' => [
        // Rôle PostgreSQL non propriétaire utilisé par l'API (RLS appliquée).
        'app_role' => env('DB_APP_ROLE', 'sigls_app'),
    ],

    // Sécurité des comptes : suspension automatique d'un compte sans
    // connexion depuis ce nombre de jours (RG-05), tâche planifiée
    // sigls:accounts-suspend-inactive.
    'accounts' => [
        'inactivity_days' => (int) env('SIGLS_ACCOUNT_INACTIVITY_DAYS', 90),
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
        // Inventaires (RG-17) : ouverture et comptage, validation par un
        // autre utilisateur, visa financier au-delà du seuil de valeur.
        'inventory.manage' => ['ADMIN', 'RESP_LOG', 'GEST_STOCK', 'RESP_ENTREPOT', 'AGENT_LOG'],
        'inventory.validate' => ['ADMIN', 'RESP_LOG', 'RESP_ENTREPOT'],
        'inventory.finance' => ['ADMIN', 'RESP_FIN'],
        // Transferts (RG-16) : création, validation par le responsable de
        // l'entrepôt source ; l'expédition demande stock.issue sur la source,
        // la réception stock.receive sur la destination.
        'transfer.create' => ['ADMIN', 'RESP_LOG', 'AGENT_LOG', 'GEST_STOCK', 'RESP_ENTREPOT'],
        'transfer.validate' => ['ADMIN', 'RESP_LOG', 'RESP_ENTREPOT'],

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
        'purchase.read' => ['ADMIN', 'DG', 'RESP_LOG', 'RESP_FIN', 'AGENT_LOG', 'AUDITEUR', 'COORD_COUSP', 'RESP_ENTREPOT', 'GEST_STOCK', 'RESP_INFO'],
        'purchase.create' => ['ADMIN', 'RESP_LOG', 'AGENT_LOG', 'RESP_INFO'],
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

        // Parc automobile (FLT). Véhicules et missions suivent le site
        // d'attache du véhicule ou de départ de la mission ; les chauffeurs
        // voient en plus les missions qui leur sont confiées.
        'fleet.read' => ['*'],
        'fleet.manage' => ['ADMIN', 'RESP_LOG', 'AGENT_LOG'],
        'mission.request' => ['DEMANDEUR', 'CHEF_SERVICE', 'RESP_LOG', 'AGENT_LOG', 'COORD_COUSP', 'DG'],
        'mission.plan' => ['RESP_LOG', 'AGENT_LOG', 'COORD_COUSP'],
        'mission.drive' => ['CHAUFFEUR', 'AGENT_LOG', 'RESP_LOG'],
        'fuel.record' => ['CHAUFFEUR', 'AGENT_LOG', 'RESP_LOG'],

        // Maintenance (MNT). Les tickets suivent le site de l'équipement ou
        // le site d'attache du véhicule. Tout utilisateur peut signaler une
        // panne sur un bien qu'il voit ; le gestionnaire affecte et valide,
        // le technicien répare. Le valideur n'est ni le technicien ni
        // l'auteur de la résolution (RG-02).
        'maintenance.read' => ['*'],
        'maintenance.report' => ['*'],
        'maintenance.manage' => ['ADMIN', 'RESP_LOG', 'AGENT_LOG', 'RESP_INFO'],
        'maintenance.work' => ['TECHNICIEN', 'AGENT_LOG', 'RESP_LOG', 'RESP_INFO'],

        // Urgences (URG), au niveau de l'organisation (module actif au
        // COUSP). Le coordonnateur ouvre et pilote l'opération et seul
        // il préempte le stock (RG-50) ; la logistique évalue les besoins,
        // déploie les équipes et suit les expéditions.
        'emergency.read' => ['*'],
        'emergency.manage' => ['ADMIN', 'COORD_COUSP', 'DG'],
        'emergency.contribute' => ['COORD_COUSP', 'RESP_LOG', 'AGENT_LOG'],
        'emergency.preempt' => ['COORD_COUSP'],
        'shipment.manage' => ['COORD_COUSP', 'RESP_LOG', 'AGENT_LOG', 'GEST_STOCK', 'RESP_ENTREPOT'],
        'shipment.track' => ['COORD_COUSP', 'RESP_LOG', 'AGENT_LOG', 'GEST_STOCK', 'RESP_ENTREPOT', 'CHAUFFEUR'],
        // Parc informatique (INF). Le matériel informatique est un équipement
        // du patrimoine (module PAT actif) : lecture et gestion suivent son
        // site. Licences et contrats se gèrent au niveau de l'organisation ;
        // la clé de licence n'est montrée qu'avec it.manage. Chaque agent
        // voit le matériel et les licences qui lui sont attribués (« Mon
        // matériel ») sans capacité particulière. Le responsable
        // informatique prépare les demandes d'achat (circuit ACH) et suit
        // les pannes informatiques (MNT).
        'it.read' => ['ADMIN', 'DG', 'RESP_LOG', 'RESP_INFO', 'AGENT_LOG', 'RESP_FIN', 'AUDITEUR', 'TECHNICIEN'],
        'it.manage' => ['ADMIN', 'RESP_INFO', 'RESP_LOG'],

        // Socle : journal d'audit (RG-03) et paramétrage des circuits (RG-04).
        'audit.read' => ['ADMIN', 'AUDITEUR', 'DG'],
        'workflow.manage' => ['ADMIN'],
        // Comptes, rôles × périmètres (US-103, US-104) : un administrateur
        // gère les comptes et attribue les périmètres de ses organisations ;
        // seul un administrateur PLATEFORME attribue un rôle PLATEFORME.
        'user.manage' => ['ADMIN'],
        // Activation des modules par organisation (INSP, COUSP) : réservée
        // à un rôle détenu sur le périmètre PLATEFORME.
        'platform.admin' => ['ADMIN'],
        // Tableaux de bord et exports (BI, §5.7).
        'report.read' => ['ADMIN', 'DG', 'RESP_LOG', 'RESP_FIN', 'COORD_COUSP', 'AUDITEUR'],
        'report.export' => ['ADMIN', 'DG', 'RESP_LOG', 'RESP_FIN', 'COORD_COUSP', 'AUDITEUR'],
    ],

    // Capacités données seulement par un rôle détenu sur le périmètre PLATEFORME.
    'platform_capabilities' => ['platform.admin'],

    'bi' => [
        // Cibles affichées sur le tableau de bord (taux entre 0 et 1, délai en jours).
        'targets' => [
            'stock_availability' => 0.95,
            'stockout' => 0.05,
            'request_satisfaction' => 0.9,
            'processing_time' => 5,
            'fefo_compliance' => 0.95,
            'fleet_availability' => 0.8,
            'maintenance_rate' => 0.1,
        ],
    ],

    'stock' => [
        // US-704 : au-delà de cette valeur absolue d'écarts (USD), le
        // responsable financier valide l'inventaire.
        'inventory_finance_threshold' => (float) env('SIGLS_INVENTORY_FINANCE_THRESHOLD', 1000),
        // US-604 : transferts en transit depuis plus de N jours signalés.
        'transfer_late_days' => 5,
    ],

    'procurement' => [
        // RG-30 : à partir de ce montant estimé, trois offres au minimum
        // sont exigées avant d'émettre le bon de commande.
        'quotation_threshold' => (float) env('SIGLS_QUOTATION_THRESHOLD', 5000),
        'min_quotations' => 3,
        'currencies' => ['USD', 'CDF', 'EUR'],
    ],

    'fleet' => [
        // RG-43 : écart de consommation (L/100 km) au-delà duquel un plein
        // est signalé comme anomalie, par rapport à la moyenne du véhicule.
        'fuel_anomaly_ratio' => (float) env('SIGLS_FUEL_ANOMALY_RATIO', 0.30),
        // Documents exigés pour qu'un véhicule parte en mission (RG-44).
        'required_documents' => ['ASSURANCE', 'CONTROLE_TECHNIQUE'],
        'vehicle_types' => ['BERLINE', '4X4', 'PICKUP', 'MINIBUS', 'CAMION', 'MOTO', 'AMBULANCE', 'BATEAU'],
        'fuel_types' => ['ESSENCE', 'DIESEL', 'HYBRIDE', 'ELECTRIQUE'],
        'document_types' => ['ASSURANCE', 'CONTROLE_TECHNIQUE', 'VIGNETTE', 'CARTE_ROSE', 'AUTORISATION'],
    ],

    'maintenance' => [
        'priorities' => ['BASSE', 'NORMALE', 'HAUTE', 'CRITIQUE'],
        // Échéance proche : un plan est signalé « bientôt dû » dans ce délai
        // (jours) ou cette distance (km).
        'due_soon_days' => 14,
        'due_soon_km' => 1000,
    ],

    'it' => [
        // Licences, contrats et garanties signalés « à renouveler » dans ce
        // délai (jours), sur l'accueil et par la tâche sigls:it-expiry-alerts.
        'expiry_alert_days' => (int) env('SIGLS_IT_EXPIRY_ALERT_DAYS', 60),
        'types' => ['POSTE_FIXE', 'PORTABLE', 'SERVEUR', 'STOCKAGE', 'RESEAU', 'SECURITE', 'ONDULEUR', 'IMPRIMANTE', 'TELEPHONIE', 'PERIPHERIQUE', 'AUTRE'],
        // Équipements d'infrastructure (salle serveur, réseau, énergie).
        'infrastructure_types' => ['SERVEUR', 'STOCKAGE', 'RESEAU', 'SECURITE', 'ONDULEUR'],
        'workstation_types' => ['POSTE_FIXE', 'PORTABLE'],
        'criticalities' => ['BASSE', 'NORMALE', 'HAUTE', 'CRITIQUE'],
        'license_types' => ['PERPETUELLE', 'ABONNEMENT', 'VOLUME', 'OEM', 'LIBRE'],
        'contract_types' => ['GARANTIE', 'SUPPORT', 'MAINTENANCE', 'HEBERGEMENT', 'CONNECTIVITE', 'AUTRE'],
    ],

    'emergency' => [
        'hazards' => ['CHOLERA', 'EBOLA', 'MPOX', 'ROUGEOLE', 'COVID19', 'PALUDISME', 'INONDATION', 'DEPLACEMENT', 'AUTRE'],
        'team_roles' => ['COORDINATION', 'LOGISTIQUE', 'EPIDEMIOLOGIE', 'PRISE_EN_CHARGE', 'LABORATOIRE', 'WASH', 'COMMUNICATION'],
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
