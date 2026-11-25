# Modules SIGLS / SIGLS modules

Monolithe modulaire (docs/02-architecture.md §2.2). Chaque module vit dans
`app/Modules/<Module>` avec ses modèles, services, politiques, événements et
routes. Les routes `app/Modules/<Module>/routes/api.php` sont chargées
automatiquement sous `/api/v1` par `App\Providers\ModuleServiceProvider`.

| Module | Contenu | Épopée |
| --- | --- | --- |
| Core | Utilisateurs, rôles, périmètres, audit, notifications, workflow, socle HTTP (Problem Details, idempotence, langue, contexte RLS) | E0, E1 |
| Reference | Organisations, sites, entrepôts, produits, catégories | E2, E3 |
| Stock | Lots, soldes, mouvements, réservations, inventaires, transferts | E4 à E7 |
| Requests | Demandes logistiques, circuit de validation, expédition, réception | phase 2 |
| Procurement | Fournisseurs, demandes d'achat, offres, BC, réceptions | phase 2 |
| Assets | Patrimoine, affectations, réforme | phase 2 |
| Fleet | Véhicules, chauffeurs, missions, carburant | phase 3 |
| Maintenance | Plans, tickets, pièces | phase 3 |
| Emergency | Opérations d'urgence, expéditions | phase 3 |
| Reporting | Indicateurs, exports | E10 |
| Sync | API de synchronisation hors ligne | E9 |

Règles : un module n'accède aux tables d'un autre que par son service public ;
seul le module Stock écrit dans `stock_balances`, `stock_movements` et
`stock_reservations` (les demandes passent par `StockService` pour réserver,
expédier et libérer). Les circuits de validation (RG-04) sont dans
`Core/Workflow`.
