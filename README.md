# SIGLS – Système Intégré de Gestion Logistique Sanitaire

SIGLS est une plateforme commune à l'INSP et au COUSP (RD Congo). Elle centralise les stocks, les approvisionnements, les équipements, le parc automobile, la maintenance et la mobilisation logistique en cas d'urgence sanitaire. Elle garantit la traçabilité complète de chaque ressource, de son acquisition à son utilisation finale.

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

Les tests de fumée vérifient 16 règles de gestion, dont FEFO, la réservation « tout ou rien », l'absence de solde négatif, l'immuabilité des mouvements et l'absence de missions qui se chevauchent. Ils tournent en CI à chaque pull request.

## Décisions confirmées

1. Une plateforme commune INSP + COUSP, avec des modules activables.
2. Plusieurs directions, sites, provinces et entrepôts.
3. Une application Web PWA, avec mode hors ligne.
4. Un hébergement hybride : serveur central cloud et nœuds locaux relais.
5. Une conception complète avant le développement.
6. Une application bilingue, en français et en anglais, dès la phase 1.
