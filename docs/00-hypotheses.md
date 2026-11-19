# 0. Décisions d'architecture et principes

Ce document fixe la conception technique de SIGLS (Système Intégré de Gestion Logistique Sanitaire). Il s'appuie sur la note fonctionnelle initiale. Les cinq décisions ouvertes ont été **confirmées le 19/11/2026**, et une sixième a été ajoutée le même jour : le bilinguisme français/anglais.

| # | Décision | Choix retenu | Documents impactés si le choix change |
| --- | --- | --- | --- |
| 1 | Structure cible | INSP et COUSP sur une plateforme commune, avec des modules activables par organisation | 02, 04 (`organizations`, `organization_modules`), 08 |
| 2 | Organisation | Plusieurs organisations, directions, provinces, sites et entrepôts, en hiérarchie arborescente | 04 (référentiel), 07 (périmètres d'accès) |
| 3 | Type d'application | Une seule application Web PWA (ordinateur, tablette, smartphone), avec mode hors ligne | 02, 05 §3, 06 |
| 4 | Hébergement | Hybride : serveur central en cloud (VPS souverain ou régional) et nœuds locaux optionnels dans les entrepôts mal connectés | 02 §4, 05 §3, 07 |
| 5 | Niveau de conception | Conception complète d'abord (cahier des charges, UML, base de données, algorithmes) ; le code vient ensuite | 08 |
| 6 | Langues | Application bilingue **français et anglais** dès la phase 1, obligatoire pour toute fonctionnalité (ajoutée le 19/11/2026) | 01 (RG-06), 04, 06, 07, 08 |

## Principes directeurs non négociables

1. **Traçabilité de bout en bout.** Chaque unité de stock et chaque équipement est rattaché à une chaîne d'événements, de l'acquisition à la consommation ou à la réforme.
2. **Immuabilité des mouvements validés.** Un mouvement n'est jamais modifié ni supprimé. Toute correction passe par un mouvement d'annulation ou d'ajustement motivé.
3. **Le serveur central fait foi.** Une opération saisie hors ligne n'est validée qu'après confirmation du serveur.
4. **Séparation des tâches.** Celui qui demande ne valide pas, et celui qui valide ne sort pas le stock.
5. **Monolithe modulaire d'abord.** Un seul déploiement, découpé en modules aux frontières nettes, qu'on pourra séparer plus tard.
6. **Bilingue par construction.** Aucun texte affiché n'est écrit en dur : chaque libellé, message, e-mail, PDF et export existe en français et en anglais.
7. **Les invariants critiques sont garantis par la base**, pas seulement par le code : pas de solde négatif, pas de sur-réservation, pas de double affectation.

## Questions encore ouvertes

Aucune ne bloque la phase 1.

- Les seuils financiers exacts qui déclenchent chaque niveau de validation des achats.
- Le fournisseur d'hébergement, et une éventuelle exigence d'héberger les données en RDC.
- La codification officielle des produits à reprendre : liste nationale des médicaments essentiels, codes GS1, etc.
- Le volume initial : nombre d'utilisateurs, d'entrepôts et de références à migrer.
