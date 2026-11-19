# 8. Backlog de la phase 1

La phase 1 livre un SIGLS utilisable en conditions réelles pour la gestion des stocks : socle, référentiel, stocks avec lots et FEFO, inventaires, transferts, alertes et un premier tableau de bord. Les demandes logistiques arrivent en phase 2. Les sorties de la phase 1 sont donc des sorties directes motivées.

**Hypothèse d'équipe :** 2 développeurs backend, 1 développeur frontend PWA, 1 testeur ou analyste métier à mi-temps, et des sprints de 2 semaines. Les estimations sont en points (1 point ≈ une demi-journée d'un développeur). La vélocité visée est de 45 points par sprint.

## 8.1 Vue d'ensemble

| Épopée | Contenu | Points | Sprints |
| --- | --- | --- | --- |
| E0 Fondations | Dépôt, CI, Docker, squelette Laravel et Next.js, schéma, conventions, internationalisation FR/EN | 31 | S1 |
| E1 Identité et accès | Comptes, connexion, TOTP, rôles × périmètres, RLS, choix de la langue | 45 | S1–S2 |
| E2 Référentiel | Organisations, modules, provinces, sites, directions, entrepôts | 23 | S2 |
| E3 Catalogue | Catégories, unités, produits, codes-barres, seuils, import | 29 | S3 |
| E4 Mouvements de stock | Réceptions, sorties FEFO, annulations, fiche de stock | 47 | S3–S4 |
| E5 Lots et qualité | Quarantaine, blocage, péremption, destruction | 19 | S4 |
| E6 Transferts | Transferts en deux temps, écarts | 24 | S5 |
| E7 Inventaires | Ouverture, gel, comptage mobile, ajustements validés | 31 | S5–S6 |
| E8 Alertes et notifications | Seuils, péremptions, e-mail, notifications in-app | 18 | S6 |
| E9 PWA hors ligne (socle) | Cache, outbox, sync push/pull pour la réception et le comptage | 39 | S6–S7 |
| E10 Audit et tableau de bord | Journal d'audit, tableau de bord stock, exports | 22 | S7 |
| E11 Mise en production | Migration des données initiales, recette, sécurité, formation | 30 | S8 |
| **Total** | | **358** | **8 sprints, environ 16 semaines** |

## 8.2 User stories

Format : *En tant que … je veux … afin de …*. Une story est terminée lorsque ses critères d'acceptation sont vérifiés par un test automatisé ou de recette, qu'elle est documentée dans l'OpenAPI et qu'elle a été relue.

### E0 Fondations

| ID | Story | Pts | Critères d'acceptation |
| --- | --- | --- | --- |
| US-001 | En tant que développeur, je veux un environnement Docker Compose (Laravel, Next.js, PostgreSQL 16, Redis, stockage S3, Mailpit) lancé en une commande | 5 | `docker compose up` démarre tout, et `/health` répond 200 |
| US-002 | En tant que développeur, je veux une CI sur chaque PR (lint, PHPStan, tests PHP et JS, test du schéma SQL) | 5 | Une PR rouge ne peut pas être fusionnée |
| US-003 | En tant que développeur, je veux des migrations Laravel équivalentes à `database/schema.sql` | 8 | Le diff `pg_dump --schema-only` entre les migrations et le schéma de référence est vide ; `smoke_test.sql` passe |
| US-004 | En tant que développeur, je veux la structure modulaire `app/Modules/*` et un middleware qui pose `app.user_id` et `app.org_ids` | 5 | Un test vérifie qu'une requête sans organisation autorisée ne lit aucune ligne (RLS) |
| US-005 | En tant que développeur, je veux un format d'erreur Problem Details et la gestion de `Idempotency-Key` | 3 | Le même POST avec la même clé renvoie la même réponse et n'écrit qu'une fois |
| US-006 | En tant que développeur, je veux l'internationalisation français/anglais en place dès le départ : fichiers de traduction, détection de la langue, formatage des dates, nombres et devises, et un contrôle en CI des clés manquantes | 5 | Le build échoue si une clé manque dans `fr` ou `en` ; l'API répond selon `Accept-Language` |

### E1 Identité et accès

| ID | Story | Pts | Critères d'acceptation |
| --- | --- | --- | --- |
| US-101 | En tant qu'utilisateur, je veux me connecter avec mon e-mail et mon mot de passe | 5 | Verrouillage de 15 min après 5 échecs ; chaque tentative est journalisée dans `login_history` |
| US-102 | En tant que DG, RESP_FIN, ADMIN ou COORD_COUSP, je dois activer un second facteur TOTP | 5 | Connexion refusée sans code ; codes de secours générés une fois |
| US-103 | En tant qu'administrateur, je veux créer, suspendre et désactiver des comptes | 5 | Un compte désactivé ne peut plus se connecter et son historique est conservé ; suspension automatique après 90 jours d'inactivité (RG-05) |
| US-104 | En tant qu'administrateur, je veux attribuer un rôle sur un périmètre (organisation, province, site, entrepôt, direction), avec des dates de validité | 8 | Un gestionnaire de l'entrepôt A ne voit pas le stock de l'entrepôt B ; un périmètre province couvre ses sites (RG-01) |
| US-105 | En tant que système, je refuse qu'un utilisateur valide une pièce qu'il a créée | 3 | Renvoie 403 `SEPARATION_TACHES` (RG-02) |
| US-106 | En tant qu'utilisateur, je veux voir mon profil, mes rôles et mes modules actifs (`/me`) | 3 | Les menus de la PWA correspondent aux permissions |
| US-107 | En tant qu'administrateur, je veux une matrice des permissions par rôle, paramétrable | 8 | Une matrice de tests rôle × action est générée et passe |
| US-108 | En tant qu'utilisateur, je veux réinitialiser mon mot de passe par e-mail | 5 | Lien à usage unique valable 30 min |
| US-109 | En tant qu'utilisateur, je veux choisir ma langue (français ou anglais) et la changer à tout moment | 3 | Le choix est mémorisé dans le profil ; l'interface, les notifications et les e-mails suivent la langue choisie |

### E2 Référentiel

| ID | Story | Pts | Critères d'acceptation |
| --- | --- | --- | --- |
| US-201 | En tant qu'administrateur plateforme, je veux créer les organisations INSP et COUSP et activer leurs modules | 5 | Un module inactif renvoie 403 `MODULE_INACTIF` et disparaît du menu |
| US-202 | En tant qu'administrateur, je veux gérer les provinces (les 26 provinces chargées d'office), les sites et leurs coordonnées GPS | 5 | Code unique par organisation ; un site inactif n'accepte plus de nouvelles opérations |
| US-203 | En tant qu'administrateur, je veux gérer l'arborescence des directions et des services | 5 | Hiérarchie parent-enfant affichée en arbre |
| US-204 | En tant qu'administrateur, je veux créer des entrepôts (central, provincial, site, transit, quarantaine, chaîne du froid) | 5 | Chaque entrepôt est rattaché à un site ; un code unique est exigé |
| US-205 | En tant qu'administrateur, je veux paramétrer les délais (expiration des réservations, alerte de péremption) par organisation | 3 | Les valeurs par défaut sont 7 jours et 90 jours |

### E3 Catalogue

| ID | Story | Pts | Critères d'acceptation |
| --- | --- | --- | --- |
| US-301 | En tant que responsable logistique, je veux gérer l'arborescence des catégories | 3 | Une catégorie qui contient des produits ne peut pas être supprimée |
| US-302 | En tant que responsable logistique, je veux créer une fiche produit (code, désignation en français et en anglais, unité, périssable, suivi par lot, chaîne du froid, durée de vie résiduelle minimale, prix de référence) | 5 | Un produit périssable est forcément suivi par lot (RG-12) |
| US-303 | En tant que gestionnaire, je veux associer un ou plusieurs codes-barres à un produit, avec un conditionnement | 3 | Un scan résout le produit et sa quantité par colis |
| US-304 | En tant que gestionnaire, je veux rechercher un produit par nom approximatif ou par scan | 5 | « gan nitril » trouve « Gants nitrile » en moins de 300 ms |
| US-305 | En tant que responsable d'entrepôt, je veux fixer les seuils minimum et maximum et le délai d'alerte de péremption par produit | 5 | Ces seuils alimentent `v_stock_alerts` |
| US-306 | En tant qu'administrateur, je veux importer le catalogue depuis un fichier Excel, avec un rapport d'erreurs | 8 | Import idempotent ; rapport ligne par ligne ; rien n'est importé en cas d'erreur bloquante |

### E4 Mouvements de stock

| ID | Story | Pts | Critères d'acceptation |
| --- | --- | --- | --- |
| US-401 | En tant que gestionnaire, je veux enregistrer une réception (don, dotation, stock initial) avec ses lots, ses dates de péremption et son coût unitaire | 8 | Les soldes sont mis à jour par trigger ; le coût moyen pondéré est recalculé ; un lot entre en QUARANTAINE si le produit l'exige |
| US-402 | En tant que gestionnaire, je veux joindre le bon de livraison ou le PV de réception (photo ou PDF) | 3 | Empreinte SHA-256 stockée ; fichier de 25 Mo au maximum (RG-32) |
| US-403 | En tant que gestionnaire, je veux faire une sortie directe motivée, avec une proposition de lots FEFO | 8 | Les lots expirés ou trop courts ne sont jamais proposés ; une déviation FEFO exige un motif (RG-13) |
| US-404 | En tant que système, je refuse toute sortie qui rendrait le stock négatif ou entamerait du stock réservé | 3 | Renvoie 409 `STOCK_INSUFFISANT` ; un test de concurrence de 50 sorties parallèles ne produit aucun solde négatif (RG-10, RG-14) |
| US-405 | En tant que gestionnaire, je veux annuler un mouvement erroné avec un motif | 5 | Un mouvement d'annulation lié est créé ; l'original reste intact ; une seule annulation est possible (RG-11) |
| US-406 | En tant qu'utilisateur, je veux consulter la fiche de stock d'un produit (mouvements, soldes par lot, valeur) | 8 | Filtres par période, lot et type ; export XLSX |
| US-407 | En tant que gestionnaire, je veux enregistrer une perte ou un produit endommagé (quantité bloquée, puis destruction) | 5 | Motif obligatoire ; le PV de destruction est joint |
| US-408 | En tant que gestionnaire, je veux imprimer un bon de sortie en PDF numéroté | 3 | Numéro `BS-ORG-AAAA-NNNNNN` sans trou |
| US-409 | En tant que gestionnaire, je veux scanner un produit pour pré-remplir une ligne de réception ou de sortie | 4 | Fonctionne avec la caméra du smartphone et avec une douchette |

### E5 Lots et qualité

| ID | Story | Pts | Critères d'acceptation |
| --- | --- | --- | --- |
| US-501 | En tant que responsable qualité ou d'entrepôt, je veux libérer ou rejeter un lot en quarantaine | 5 | Un lot en quarantaine n'est jamais disponible |
| US-502 | En tant que responsable, je veux bloquer un lot (rappel fournisseur) avec un motif, dans tous les entrepôts | 5 | Le disponible tombe à zéro partout ; la liste des sorties passées du lot s'affiche, avec les bénéficiaires (ENF-T3) |
| US-503 | En tant que système, je passe chaque nuit les lots expirés au statut EXPIRE et j'alerte | 3 | Job planifié ; notification au responsable d'entrepôt (RG-15) |
| US-504 | En tant que responsable, je veux détruire des lots expirés avec un PV | 6 | Mouvement DESTRUCTION et PV joint ; la valeur détruite figure dans le rapport |

### E6 Transferts

| ID | Story | Pts | Critères d'acceptation |
| --- | --- | --- | --- |
| US-601 | En tant que responsable logistique, je veux créer un transfert entre deux entrepôts (y compris entre INSP et COUSP) | 8 | Validation par le responsable de l'entrepôt source |
| US-602 | En tant que gestionnaire source, je veux expédier le transfert en scannant les lots | 5 | Mouvements TRANSFERT_SORTIE ; transfert au statut EXPEDIE |
| US-603 | En tant que gestionnaire destinataire, je veux réceptionner et déclarer les écarts | 8 | Mouvements TRANSFERT_ENTREE ; un écart exige un motif et est tracé comme perte en transit (RG-16) |
| US-604 | En tant que responsable logistique, je veux voir les transferts en transit depuis plus de N jours | 3 | Liste et alerte |

### E7 Inventaires

| ID | Story | Pts | Critères d'acceptation |
| --- | --- | --- | --- |
| US-701 | En tant que responsable d'entrepôt, je veux ouvrir un inventaire complet, tournant ou ciblé | 5 | Un seul inventaire ouvert par entrepôt ; un inventaire complet gèle les sorties (RG-17) |
| US-702 | En tant qu'agent, je veux compter sur smartphone, même hors ligne | 8 | Comptages mis en file puis synchronisés ; double comptage divergent signalé |
| US-703 | En tant que responsable, je veux voir les écarts valorisés et les justifier | 5 | Écart = compté − théorique, valorisé au coût moyen |
| US-704 | En tant que responsable d'entrepôt (autre que le créateur), je veux valider l'inventaire | 8 | Les ajustements sont générés et l'entrepôt dégelé ; au-delà du seuil de valeur, le responsable financier doit aussi valider |
| US-705 | En tant qu'auditeur, je veux le PV d'inventaire en PDF | 5 | Signatures, écarts, motifs |

### E8 Alertes et notifications

| ID | Story | Pts | Critères d'acceptation |
| --- | --- | --- | --- |
| US-801 | En tant que gestionnaire, je reçois une alerte quand un produit passe sous son seuil ou à zéro | 5 | Une seule alerte par situation (dédoublonnage) ; niveaux attention et critique (RG-18) |
| US-802 | En tant que responsable, je reçois la liste hebdomadaire des lots qui expirent dans moins de N jours | 5 | E-mail récapitulatif chaque lundi à 8 h, heure du site |
| US-803 | En tant qu'utilisateur, je vois mes notifications dans l'application et je les marque comme lues | 5 | Badge du nombre de non-lues |
| US-804 | En tant qu'utilisateur, je choisis mes canaux de notification | 3 | Notifications dans l'application et par e-mail ; le SMS viendra en phase 3 |

### E9 PWA hors ligne (socle)

| ID | Story | Pts | Critères d'acceptation |
| --- | --- | --- | --- |
| US-901 | En tant qu'utilisateur, je veux installer SIGLS sur mon smartphone et le rouvrir sans réseau | 8 | Shell de l'application en cache ; dernière date de synchronisation affichée |
| US-902 | En tant que gestionnaire, je veux consulter hors ligne les produits et les soldes de mes entrepôts | 8 | Données issues de `/sync/bootstrap` et `/sync/pull` ; mention « au JJ/MM HH:MM » |
| US-903 | En tant que gestionnaire, je veux saisir une réception hors ligne, qui sera envoyée au retour du réseau | 10 | Outbox IndexedDB ; renvoi idempotent (`client_op_id`) ; statut « en attente » jusqu'à l'accusé du serveur |
| US-904 | En tant qu'utilisateur, je veux voir et résoudre mes opérations en conflit | 8 | Écran « À résoudre » : corriger et renvoyer, abandonner ou transmettre |
| US-905 | En tant que système, je refuse hors ligne les validations et les affectations critiques | 5 | Bouton désactivé, avec l'explication « connexion requise » |

### E10 Audit et tableau de bord

| ID | Story | Pts | Critères d'acceptation |
| --- | --- | --- | --- |
| US-1001 | En tant qu'auditeur, je veux consulter le journal d'audit d'une entité et l'exporter | 5 | Valeurs avant et après lisibles ; filtres par utilisateur et par période |
| US-1002 | En tant que direction, je veux un tableau de bord stock : références, ruptures, valeur du stock, lots proches de la péremption, par province, site et entrepôt | 10 | Chargement en moins de 3 s ; chiffres identiques aux vues SQL |
| US-1003 | En tant que responsable, je veux exporter l'état du stock à une date donnée | 7 | Reconstitué à partir des mouvements ; XLSX et PDF |

### E11 Mise en production

| ID | Story | Pts | Critères d'acceptation |
| --- | --- | --- | --- |
| US-1101 | En tant qu'administrateur, je veux importer les stocks initiaux de chaque entrepôt (mouvements STOCK_INITIAL) | 8 | Rapprochement signé avec l'inventaire de démarrage |
| US-1102 | En tant que direction, je veux une recette par les référents métier de l'INSP et du COUSP | 8 | PV de recette ; 0 anomalie bloquante |
| US-1103 | En tant que DSI, je veux un test d'intrusion et un test de restauration réussis | 8 | Rapports joints (ENF-S8, ENF-D5) |
| US-1104 | En tant qu'utilisateur, je veux une formation et un guide par rôle | 6 | Guides gestionnaire, responsable d'entrepôt et administrateur |

## 8.3 Ordonnancement

```mermaid
gantt
    title Phase 1 – 8 sprints de 2 semaines
    dateFormat YYYY-MM-DD
    axisFormat %d/%m
    section Socle
    E0 Fondations              :s1, 2027-01-04, 14d
    E1 Identité et accès       :after s1, 21d
    E2 Référentiel             :2027-01-18, 14d
    section Stock
    E3 Catalogue               :2027-02-01, 14d
    E4 Mouvements              :2027-02-01, 28d
    E5 Lots et qualité         :2027-02-15, 14d
    E6 Transferts              :2027-03-01, 14d
    E7 Inventaires             :2027-03-01, 28d
    section Transverse
    E8 Alertes                 :2027-03-15, 14d
    E9 PWA hors ligne          :2027-03-15, 28d
    E10 Audit et tableau de bord :2027-03-29, 14d
    section Livraison
    E11 Mise en production     :2027-04-12, 14d
```

Les dates sont indicatives : elles supposent un démarrage le 4 janvier 2027, à ajuster selon l'équipe réellement mobilisée.

## 8.4 Définition de « terminé » pour la phase 1

1. Toutes les stories E0 à E11 sont acceptées, chacune vérifiée en français et en anglais.
2. Le test de concurrence sur les sorties et les réservations passe : 50 requêtes parallèles, aucun solde incohérent.
3. Les tests de fumée du schéma et les tests d'autorisation passent en CI.
4. Les sauvegardes et la restauration sont testées, et le PV est signé.
5. Un pilote tourne pendant 4 semaines dans 2 entrepôts : un central à Kinshasa et un provincial.
