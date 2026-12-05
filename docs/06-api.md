# 6. Contrat d'API REST

L'API est servie en JSON sur HTTPS, sous le préfixe `/api/v1`. Elle est consommée par la PWA et ouverte aux systèmes partenaires (DHIS2, eLMIS, ERP financier) grâce à des jetons dédiés. Le contrat complet sera publié en OpenAPI 3.1 (`docs/openapi.yaml`) dès la phase 1 ; cette section en fixe les règles et la liste des ressources.

## 6.1 Conventions

| Sujet | Règle |
| --- | --- |
| Authentification | `POST /auth/login` renvoie un jeton Sanctum, valable 12 h et renouvelable. TOTP est obligatoire pour les rôles ADMIN, DG, RESP_FIN et COORD_COUSP. Les partenaires utilisent un jeton machine avec des capacités restreintes |
| Organisation active | En-tête `X-Organization-Id`. Le serveur vérifie qu'elle fait partie des périmètres de l'utilisateur |
| Idempotence | En-tête `Idempotency-Key` (UUID) **obligatoire** sur tout POST qui crée un mouvement, une réservation ou une pièce. La même clé renvoie la même réponse pendant 7 jours |
| Concurrence | `ETag` et `If-Match` (valeur de `version`) sur les PATCH et sur les actions de workflow. Un écart produit un 409 `VERSION` |
| Pagination | Par curseur : `?cursor=…&limit=50` (200 au maximum). La réponse porte `{ data, next_cursor }` |
| Filtres | `?filter[status]=SOUMISE&filter[warehouse_id]=3&sort=-created_at` |
| Dates | ISO 8601 avec fuseau. Le serveur renvoie de l'UTC |
| Langue | `Accept-Language: fr` ou `en`. À défaut, la langue préférée de l'utilisateur. Les champs traduisibles sont renvoyés dans la langue demandée (`name`) ; `?translations=all` renvoie les deux (`name_translations: {fr, en}`) pour les écrans d'administration. Les messages d'erreur (`title`, `detail`) sont traduits ; `code` est stable et ne dépend pas de la langue |
| Actions de workflow | Ce sont des sous-ressources en POST (`/requests/{id}/submit`), jamais un PATCH du champ `status` |

### Format d'erreur (RFC 9457 Problem Details)

```json
{
  "type": "https://sigls.example/errors/stock-insuffisant",
  "title": "Stock insuffisant",
  "status": 409,
  "code": "STOCK_INSUFFISANT",
  "detail": "Gants nitrile M : 80 disponibles, 100 demandés à l'entrepôt WH-KIN",
  "errors": [{ "field": "items[0].quantity", "code": "STOCK_INSUFFISANT", "available": 80 }],
  "proposal": { "...": "nouvelle allocation FEFO" },
  "request_id": "…"
}
```

| HTTP | Codes métier |
| --- | --- |
| 400 | `VALIDATION` |
| 401 | `NON_AUTHENTIFIE`, `TOTP_REQUIS`, `IDENTIFIANTS_INVALIDES` (même réponse pour une adresse inconnue) |
| 403 | `COMPTE_INACTIF` (compte suspendu ou désactivé), `PERMISSION`, `PERIMETRE`, `MODULE_INACTIF`, `SEPARATION_TACHES` |
| 404 | `INTROUVABLE` (aussi renvoyé hors périmètre, pour ne pas révéler l'existence d'une ressource) |
| 409 | `VERSION`, `ETAT_INVALIDE`, `STOCK_INSUFFISANT`, `STOCK_CHANGED`, `LOT_NON_DISPONIBLE`, `ENTREPOT_GELE`, `VEHICULE_INDISPONIBLE`, `DEJA_AFFECTE`, `IDEMPOTENCE_EN_COURS` (même `Idempotency-Key` encore en traitement) |
| 422 | `REGLE_METIER` (avec la RG concernée), `IDEMPOTENCE_CONFLIT` (même `Idempotency-Key` réutilisée pour une requête différente) |
| 429 | `TROP_DE_REQUETES` (limitation de débit), `COMPTE_VERROUILLE` (5 échecs de connexion : 15 min, avec `Retry-After`) |

## 6.2 Ressources

### Socle et référentiel

| Méthode | Chemin | Description | Permission |
| --- | --- | --- | --- |
| POST | `/auth/login`, `/auth/totp`, `/auth/logout` | Session. Un compte suspendu pour inactivité reçoit 403 `COMPTE_SUSPENDU_INACTIVITE` (RG-05) | — |
| POST | `/auth/password` (`current_password`, `password`, `password_confirmation`) | Changer son mot de passe (12 caractères, lettres et chiffres, différent de l'actuel). Obligatoire quand le profil porte `must_change_password` (première connexion, mot de passe fixé par un administrateur) : d'ici là, toute autre route que `/me`, `/auth/password` et `/auth/logout` répond 403 `MOT_DE_PASSE_A_CHANGER`. Révoque les autres jetons du compte | — |
| GET | `/me` | Profil, rôles × périmètres, modules actifs, langue préférée | — |
| PATCH | `/me/preferences` | Changer de langue (`fr` ou `en`) | — |
| GET, POST, PATCH | `/admin/users`, `/admin/users/{id}` (filtres `organization_id`, `status`, `role`, `q`) | Comptes : création avec mot de passe initial, identité, langue, statut `ACTIF`/`SUSPENDU`/`DESACTIVE`, nouveau mot de passe. Suspendre, désactiver ou changer le mot de passe révoque les jetons. Le mot de passe fixé par l'administrateur est provisoire (`must_change_password`). Un compte n'est jamais supprimé (RG-05). La tâche `sigls:accounts-suspend-inactive` (chaque nuit à 01:30) suspend les comptes sans connexion depuis 90 jours (`status_reason` = `INACTIVITE`, audit `SUSPENSION_AUTO`, notification des administrateurs) ; une réactivation redonne 90 jours | `user.manage` |
| POST | `/admin/users/{id}/role-scopes` ; DELETE `/admin/users/{id}/role-scopes/{rid}` | Attribuer (`role`, `scope_type`, `scope_id`, `valid_from`, `valid_to`) ou retirer un rôle sur un périmètre, dans les organisations administrées ; un rôle `PLATEFORME` est réservé à un administrateur de la plateforme. Erreurs 422 : `EMAIL_UTILISE`, `ROLE_DEJA_ATTRIBUE`, `PERIMETRE_HORS_ORGANISATION`, `PLATEFORME_RESERVEE`, `ACTION_SUR_SOI` | `user.manage` |
| GET | `/admin/users/options` | Organisations, rôles (libellés traduits), types de périmètre, provinces, sites, entrepôts et directions attribuables | `user.manage` |
| GET ; PATCH | `/admin/modules` ; `/admin/organizations/{id}/modules/{code}` (`enabled`) | Matrice organisations × modules et activation d'un module. Le socle `SOC` ne se désactive pas (422 `MODULE_SOCLE`). Audité | `platform.admin` (rôle sur le périmètre `PLATEFORME`) |
| GET, POST, PATCH | `/provinces`, `/sites`, `/departments`, `/warehouses` | Référentiel | `reference.manage` (lecture pour tous) |
| GET, POST, PATCH | `/categories`, `/products`, `/products/{id}/barcodes` | Catalogue | `catalog.manage` |
| GET | `/products/lookup?barcode=…` | Résolution d'un scan | `stock.read` |
| GET, PUT | `/warehouses/{id}/thresholds` | Seuils minimum et maximum, alerte de péremption | `stock.threshold` |
| GET, POST, PATCH | `/admin/workflows`, `/admin/workflows/{id}` | Circuits de validation | `workflow.manage` |
| GET | `/notifications` ; POST `/notifications/{id}/read` | Notifications | — |
| GET | `/audit-logs?entity=…&entity_id=…` | Journal d'audit | `audit.read` |
| POST | `/attachments` (multipart) ; GET `/attachments/{id}` | Pièces justificatives, URL signée valable 5 min | Selon le propriétaire |

### Stocks

| Méthode | Chemin | Description | Permission |
| --- | --- | --- | --- |
| GET | `/stock/balances?warehouse_id=&product_id=` | Soldes par produit, avec le détail par lot via `?by=lot` | `stock.read` |
| GET | `/stock/fefo?product_id=&warehouse_id=&delivery_date=` | Lots candidats FEFO | `stock.read` |
| GET | `/stock/movements` | Fiche de stock (filtres : produit, lot, période, type) | `stock.read` |
| POST | `/stock/receipts` | Réception hors achat (don, dotation, stock initial) : création des lots et mouvements d'entrée | `stock.receive` |
| POST | `/stock/issues` | Sortie directe hors demande (consommation interne), avec motif | `stock.issue` |
| POST | `/stock/movements/{id}/reverse` | Annulation motivée | `stock.reverse` |
| POST | `/stock/adjustments` ; POST `/stock/adjustments/{id}/approve` | Ajustement soumis à validation | `stock.adjust` / `stock.adjust.approve` |
| GET, POST | `/stock/lots/{id}` ; POST `/stock/lots/{id}/block`, `/release` | Blocage ou libération (contrôle qualité, rappel) | `stock.quality` |
| POST | `/transfers` ; `/transfers/{id}/submit`, `/approve`, `/ship`, `/receive` | Transferts en deux temps | `stock.transfer` |
| POST | `/inventories` ; PUT `/inventories/{id}/lines/{lid}` ; POST `/inventories/{id}/close`, `/validate` | Inventaire | `stock.inventory` / `stock.inventory.validate` |
| GET | `/stock/alerts` | Ruptures, seuils, péremptions | `stock.read` |

### Demandes logistiques

| Méthode | Chemin | Description |
| --- | --- | --- |
| GET, POST, PATCH | `/requests`, `/requests/{id}` | Création et modification (BROUILLON uniquement) |
| POST | `/requests/{id}/submit` | Soumission |
| GET | `/requests/{id}/availability` | Proposition d'allocation multi-entrepôts FEFO |
| POST | `/requests/{id}/decisions` | `{ decision: APPROUVE, REJETE ou RENVOYE, comment, allocation? }`. La dernière étape réserve |
| POST | `/requests/{id}/prepare`, `/ship`, `/receipt`, `/close`, `/cancel` | Exécution |
| GET | `/requests/{id}/history` | Historique des statuts et des approbations |
| GET | `/requests/{id}/documents/{type}` | PDF : bon de préparation, bon de sortie, bon de livraison |

### Achats (phase 2)

`/suppliers`, `/purchase-requests` (+ `/submit`, `/decisions`), `/purchase-requests/{id}/quotations` (+ `/select`), `/purchase-orders` (+ `/approve`, `/send`), `/deliveries` (+ `/validate`, qui génère les mouvements RECEPTION).

### Patrimoine (phase 2)

`/assets` (+ `/qr` pour le PNG ou le PDF de l'étiquette), `/assets/{id}/assign`, `/return`, `/transfer`, `/disposals` (+ `/approve`), `/assets/{id}/events`, `/assets/lookup?qr=…`.

### Flotte, maintenance et urgences (phase 3)

`/vehicles` (+ `/documents`), `/drivers`, `/missions` (+ `/plan`, `/start`, `/finish`, `/close`), `/fuel-records`, `/vehicles/{id}/consumption`, `/maintenance/plans`, `/maintenance/tickets` (+ `/assign`, `/resolve`, `/validate`, `/parts`), `/emergencies` (+ `/needs`, `/teams`, `/mobilize`, `/preempt`, `/report`), `/shipments` (+ `/events`).

### Synchronisation hors ligne

| Méthode | Chemin | Description |
| --- | --- | --- |
| POST | `/sync/devices` | Enregistrement d'un appareil, qui renvoie `device_id` |
| GET | `/sync/bootstrap` | Instantané initial compressé (référentiels + soldes du périmètre) |
| POST | `/sync/push` | Lot de 100 opérations au maximum. La réponse donne le résultat de chacune : `ACCEPTEE`, `REJETEE` ou `CONFLIT` |
| GET | `/sync/pull?cursor=&limit=` | Changements depuis le curseur |
| GET | `/sync/conflicts` ; POST `/sync/conflicts/{client_op_id}/resolve` | Gestion des conflits |

### Tableaux de bord et exports

`/dashboard/summary?province_id=&site_id=&from=&to=` renvoie les indicateurs du §5.7. Les exports `/reports/{code}?format=xlsx|pdf|csv` sont générés de manière asynchrone : la réponse est un 202 avec l'URL de suivi.

## 6.3 Exemple : approbation finale avec réservation

```http
POST /api/v1/requests/1842/decisions
Authorization: Bearer …
X-Organization-Id: 1
Idempotency-Key: 0193a1c2-…
If-Match: "7"

{
  "decision": "APPROUVE",
  "comment": "Servir depuis Kinshasa",
  "allocation": [
    { "item_id": 5521, "warehouse_id": 3, "quantity": 20 },
    { "item_id": 5522, "warehouse_id": 3, "quantity": 10 }
  ]
}
```

```http
HTTP/1.1 200 OK
ETag: "8"

{
  "data": {
    "id": 1842, "number": "DEM-INSP-2026-001842", "status": "APPROUVEE",
    "reservations": [
      { "item_id": 5521, "lot_number": "LOT-B", "expiry_date": "2027-01-17", "quantity": 20 },
      { "item_id": 5522, "lot_number": "MSQ-0425", "expiry_date": "2028-04-30", "quantity": 10 }
    ],
    "reservation_expires_at": "2026-11-26T09:00:00Z"
  }
}
```
