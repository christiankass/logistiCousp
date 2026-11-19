# 2. Architecture technique

SIGLS est un monolithe modulaire Laravel, exposé par une API REST et utilisé à travers une PWA Next.js. Au serveur central, PostgreSQL est la source de vérité unique.

## 2.1 Pile retenue

| Couche | Technologie | Version cible | Rôle |
| --- | --- | --- | --- |
| Frontend | Next.js (React, TypeScript), PWA | 15.x | Interface, mode hors ligne, scan de QR codes et de codes-barres par la caméra |
| Stockage client | IndexedDB (Dexie.js) et Service Worker (Workbox) | — | Cache des référentiels, file des opérations en attente (outbox) |
| Backend | Laravel (PHP 8.3) | 13.x | Règles métier, workflow, API, files d'attente. Laravel 11 n'a plus de correctifs de sécurité depuis mars 2026 : le développement démarre donc sur Laravel 13 |
| Authentification | Laravel Sanctum (jetons) et TOTP pour les rôles sensibles | — | Sessions PWA, double facteur |
| Base de données | PostgreSQL | 16 | Transactions, contraintes, contraintes d'exclusion, RLS |
| Cache et files | Redis | 7 | Cache, verrous applicatifs, jobs (Laravel Horizon) |
| Fichiers | Stockage objet compatible S3 (SeaweedFS en local, MinIO n'étant plus publié en image Docker) | — | Justificatifs, PV, photos |
| Internationalisation | next-intl (PWA), traductions Laravel (`lang/fr`, `lang/en`), ICU MessageFormat | — | Interface, e-mails, PDF et exports en français et en anglais |
| Notifications | E-mail SMTP, notifications dans l'application, SMS par passerelle locale (en option) | — | Alertes et validations |
| Rapports | Génération PDF (Browsershot ou DomPDF), exports XLSX | — | Bons, PV, rapports |
| Infrastructure | Docker Compose, Nginx, Linux, sauvegardes pgBackRest | — | Déploiement reproductible |
| Supervision | Prometheus et Grafana, GlitchTip (compatible Sentry, auto-hébergé) | — | Métriques, erreurs, alertes d'exploitation |

## 2.2 Découpage du monolithe

Chaque module Laravel vit dans `app/Modules/<Module>`, avec ses modèles, ses services, ses politiques d'accès, ses événements et ses routes. Les dépendances obéissent à ces règles :

- Un module n'accède aux tables d'un autre module qu'en passant par son service public (par exemple `StockService::reserve()`), jamais par une requête directe.
- Les modules communiquent par des événements de domaine (`RequestApproved`, `GoodsReceived`, `LotExpired`), traités par des listeners en file d'attente.
- Seul le module STK écrit dans `stock_balances`, `stock_movements` et `stock_reservations`.
- Les invariants de stock sont garantis à deux niveaux : par le service, pour donner un message d'erreur clair, et par la base (triggers et CHECK), comme filet de sécurité.

```
app/Modules/
  Core/        utilisateurs, rôles, périmètres, audit, notifications, workflow
  Reference/   organisations, sites, entrepôts, produits, catégories
  Stock/       lots, soldes, mouvements, réservations, inventaires, transferts
  Requests/    demandes logistiques
  Procurement/ fournisseurs, demandes d'achat, offres, BC, réceptions
  Assets/      patrimoine, affectations, réforme
  Fleet/       véhicules, chauffeurs, missions, carburant
  Maintenance/ plans, tickets, pièces
  Emergency/   opérations d'urgence, expéditions
  Reporting/   indicateurs, exports
  Sync/        API de synchronisation hors ligne
```

## 2.3 Multi-organisation

Il n'y a qu'une seule base. Chaque table métier porte une colonne `organization_id`. Des politiques Row Level Security PostgreSQL ajoutent une défense en profondeur : l'API fixe la variable de session `app.org_ids` à chaque requête, et le rôle applicatif `sigls_app` n'est pas propriétaire des tables.

La table `organization_modules` active ou désactive chaque module par organisation. Sur un module inactif, l'API renvoie 403 et la PWA masque les menus correspondants.

Les référentiels nationaux (produits, catégories, provinces) sont partagés. Les stocks, les demandes et les équipements sont propres à chaque organisation. Un transfert entre INSP et COUSP passe donc par un circuit explicite (`transfers.dest_organization_id`).

## 2.4 Déploiement hybride

```mermaid
flowchart LR
    subgraph Terrain["Terrain (connexion instable)"]
        PWA1["PWA navigateur<br/>IndexedDB + outbox"]
        PWA2["PWA smartphone"]
    end
    subgraph Local["Entrepôt ou site provincial (optionnel)"]
        LN["Nœud local<br/>Nginx + cache lecture<br/>+ relais store-and-forward"]
    end
    subgraph Cloud["Serveur central (cloud)"]
        NG["Nginx + TLS"]
        API["Laravel API<br/>monolithe modulaire"]
        WK["Workers Horizon<br/>alertes, sync, PDF"]
        PG[("PostgreSQL 16<br/>primaire")]
        RD[("Redis")]
        S3[("Stockage objet")]
    end
    subgraph DR["Site de secours (locaux de l'institution)"]
        PGR[("PostgreSQL réplica<br/>streaming")]
        BK[("Sauvegardes<br/>pgBackRest")]
    end
    PWA1 -- HTTPS --> NG
    PWA2 -- HTTPS --> LN
    LN -- "HTTPS, file d'attente" --> NG
    NG --> API
    API --> PG
    API --> RD
    API --> S3
    WK --> PG
    WK --> RD
    PG -- réplication --> PGR
    PG -- "WAL + complète hebdo" --> BK
```

Le serveur central est le seul à écrire dans la base. Le nœud local n'est pas une seconde base où l'on peut écrire. Il sert les fichiers statiques et les référentiels en cache, et relaie les opérations en file vers le central quand la liaison revient. Ce choix évite la réplication multi-maître et les conflits qu'elle provoquerait sur les soldes.

Le réplica installé dans les locaux de l'institution sert à la reprise d'activité et aux rapports lourds, en lecture.

## 2.5 Environnements

| Environnement | Usage | Données |
| --- | --- | --- |
| Développement | Postes des développeurs, Docker Compose | Jeu de données fictif |
| Recette | Tests fonctionnels par les référents métier | Copie anonymisée |
| Pré-production | Tests de charge, de restauration et de sécurité | Copie anonymisée |
| Production | Exploitation | Données réelles |
