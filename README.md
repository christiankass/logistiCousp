# SIGLS – Système Intégré de Gestion Logistique Sanitaire

SIGLS est une plateforme commune à l'INSP et au COUSP (RD Congo). Elle centralise les stocks, les approvisionnements, les équipements, le parc automobile, la maintenance et la mobilisation logistique en cas d'urgence sanitaire. Elle garantit la traçabilité complète de chaque ressource, de son acquisition à son utilisation finale.

## Démarrer en local

Prérequis : Docker et Docker Compose.

**Sous Windows, sans ligne de commande** : double-cliquez sur
`demarrer-sigls.bat` (mise à jour, ports libres, démarrage, ouverture du
navigateur) et sur `arreter-sigls.bat` pour arrêter. Mode d'emploi :
[docs/demarrer-sous-windows.md](docs/demarrer-sous-windows.md).
Ces scripts lancent l'interface compilée (`docker-compose.rapide.yml`) :
toutes les pages sont rapides dès la première ouverture. `docker compose up`
seul lance l'interface en mode développement (rechargement à chaud).

```bash
docker compose up
```

| Service | URL |
| --- | --- |
| PWA (français / anglais) | http://localhost:3000/fr · http://localhost:3000/en |
| API | http://localhost:8000/api/v1/meta · santé : http://localhost:8000/health |
| E-mails de test (Mailpit) | http://localhost:8025 |
| Stockage S3 (SeaweedFS) | http://localhost:8333 |

Au premier démarrage, l'API installe ses dépendances, applique les migrations
et crée les données de démonstration (environ 2 minutes).

**Compte de démonstration** (développement uniquement) : `admin@sigls.local`,
mot de passe `change-me-dev-only` (modifiable avec `SIGLS_DEV_ADMIN_PASSWORD`
avant le premier démarrage). Après 5 mots de passe erronés, le compte est
verrouillé 15 minutes.

### Module Stocks

Une fois connecté, le bouton « Ouvrir le module Stocks » de l'accueil mène à
`/fr/stock` (ou `/en/stock`) : stock par entrepôt (par produit ou par lot),
produits, mouvements (avec annulation motivée), nouvelle entrée (réception ou
stock initial) et nouvelle sortie (lots proposés selon FEFO). Le jeu de
démonstration contient 6 produits et un stock de départ dans l'entrepôt
central INSP de Kinshasa. Les droits suivent le rôle et son périmètre
(organisation, province, site ou entrepôt) : voir `capabilities` dans
`backend/config/sigls.php`.

### Module Demandes logistiques

Le bouton « Ouvrir les demandes logistiques » de l'accueil mène à
`/fr/requests` (ou `/en/requests`). Une demande part en brouillon, puis passe
dans le circuit de validation de son organisation (chef de service, puis
responsable logistique ; le directeur général en plus au-delà de 5 000 USD).
À la dernière étape, le stock est réservé lot par lot (FEFO), tout ou rien ;
le magasinier prépare et expédie (sorties de stock), puis le demandeur
confirme la réception. Comptes de démonstration, avec le même mot de passe que
l'administrateur : `demandeur@sigls.local`, `chef.service@sigls.local`,
`logistique@sigls.local` et `magasinier@sigls.local`. Une demande soumise
attend déjà la validation du chef de service.

### Ports

Si un port est déjà utilisé par une autre application, créez à côté de
`docker-compose.yml` un fichier `.env` (non versionné) qui en choisit d'autres :

```dotenv
SIGLS_WEB_PORT=3010      # PWA (3000 par défaut)
SIGLS_API_PORT=8010      # API (8000)
SIGLS_PG_PORT=5434       # PostgreSQL (5432)
SIGLS_REDIS_PORT=6380    # Redis (6379)
SIGLS_MAIL_UI_PORT=8026  # Mailpit (8025)
SIGLS_SMTP_PORT=1026     # SMTP de test (1025)
SIGLS_S3_PORT=8334       # S3 (8333)
```

Les adresses changent en conséquence (par exemple http://localhost:3010/fr) ;
la PWA et l'API restent reliées automatiquement.

### Windows

Le dépôt force les fins de ligne Unix (LF) sur les scripts (`.gitattributes`).
Un clone fait avant cette règle peut garder des scripts en CRLF, et la base ou
l'API ne démarrent alors pas : supprimez le dossier et clonez à nouveau, ou
lancez `git rm --cached -r . && git reset --hard`. Détails : [backend/README.md](backend/README.md) et
[CONTRIBUTING.md](CONTRIBUTING.md).

## Structure du dépôt

| Dossier | Contenu |
| --- | --- |
| `backend/` | API Laravel 13 (PHP 8.3), modules dans `app/Modules/*` |
| `frontend/` | PWA Next.js 15, next-intl (`/fr`, `/en`) |
| `database/` | Schéma PostgreSQL de référence et tests de fumée |
| `docker/` | Images et initialisation des services |
| `scripts/` | Contrôles utilisés par la CI |
| `docs/` | Cahier des charges technique |

## Cahier des charges technique

| Document | Contenu |
| --- | --- |
| [00 – Décisions et principes](docs/00-hypotheses.md) | Les 5 décisions d'architecture confirmées, les principes et les questions ouvertes |
| [01 – Exigences fonctionnelles](docs/01-exigences.md) | Modules, phases, rôles × périmètres, règles de gestion RG-01 à RG-51 |
| [02 – Architecture technique](docs/02-architecture.md) | Monolithe modulaire Laravel, PWA Next.js, PostgreSQL, déploiement hybride |
| [03 – Modélisation UML](docs/03-uml.md) | Cas d'utilisation, classes, séquences, diagrammes d'états (Mermaid) |
| [04 – Base de données](docs/04-base-de-donnees.md) | Conventions, modèle entité-relation, invariants garantis par la base |
| [05 – Algorithmes](docs/05-algorithmes.md) | FEFO, réservation transactionnelle, synchronisation hors ligne et conflits, inventaire, missions, indicateurs |
| [06 – API REST](docs/06-api.md) | Conventions, codes d'erreur, ressources, exemple |
| [07 – Exigences non fonctionnelles](docs/07-exigences-non-fonctionnelles.md) | Sécurité, performance, sauvegarde, connectivité, exploitation |
| [08 – Backlog phase 1](docs/08-backlog-phase1.md) | 12 épopées, 64 user stories avec leurs critères d'acceptation, 358 points, 8 sprints |

## Schéma de base de données

`database/schema.sql` est le schéma PostgreSQL 16 de référence. Il compte 68 tables et vues. Il contient les triggers d'immuabilité et de tenue des soldes, ainsi que les fonctions FEFO et de réservation.

```bash
createdb sigls
psql -d sigls -v ON_ERROR_STOP=1 -f database/schema.sql -f database/tests/smoke_test.sql
```

Les tests de fumée vérifient 16 règles de gestion, dont FEFO, la réservation « tout ou rien », l'absence de solde négatif, l'immuabilité des mouvements et l'absence de missions qui se chevauchent. Ils tournent en CI à chaque pull request, sur le schéma de référence et sur la base produite par les migrations Laravel.

## Décisions confirmées

1. Une plateforme commune INSP + COUSP, avec des modules activables.
2. Plusieurs directions, sites, provinces et entrepôts.
3. Une application Web PWA, avec mode hors ligne.
4. Un hébergement hybride : serveur central cloud et nœuds locaux relais.
5. Une conception complète avant le développement.
6. Une application bilingue, en français et en anglais, dès la phase 1.
