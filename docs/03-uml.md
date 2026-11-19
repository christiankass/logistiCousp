# 3. Modélisation UML

Les diagrammes sont écrits en Mermaid pour être versionnés avec le code ; GitHub les affiche directement. Mermaid n'ayant pas de diagramme de cas d'utilisation natif, les cas d'utilisation sont représentés par un graphe acteurs → cas, regroupés par module.

## 3.1 Cas d'utilisation principaux

```mermaid
flowchart LR
    DEM([Demandeur])
    CHS([Chef de service])
    RLOG([Responsable logistique])
    GST([Gestionnaire de stock])
    RENT([Responsable d'entrepôt])
    AGT([Agent logistique])
    FIN([Responsable financier])
    DG([Directeur général])
    CO([Coordonnateur COUSP])
    AUD([Auditeur])
    ADM([Administrateur])

    subgraph STK[Stocks]
        U1((Réceptionner des produits))
        U2((Sortir du stock FEFO))
        U3((Transférer entre entrepôts))
        U4((Réaliser un inventaire))
        U5((Valider un ajustement))
    end
    subgraph DEMS[Demandes]
        U6((Créer et soumettre une demande))
        U7((Valider une demande))
        U8((Arbitrer la source et réserver))
        U9((Préparer et expédier))
        U10((Confirmer la réception))
    end
    subgraph ACHS[Achats]
        U11((Créer une demande d'achat))
        U12((Autoriser un achat))
    end
    subgraph URGS[Urgences]
        U13((Ouvrir une opération d'urgence))
        U14((Mobiliser stocks et véhicules))
    end
    subgraph SOCS[Socle]
        U15((Gérer comptes, rôles, périmètres))
        U16((Consulter l'audit et les rapports))
    end

    DEM --> U6
    DEM --> U10
    CHS --> U7
    RLOG --> U7
    RLOG --> U8
    RLOG --> U3
    RLOG --> U11
    GST --> U1
    GST --> U2
    GST --> U4
    RENT --> U5
    AGT --> U9
    FIN --> U12
    DG --> U12
    CO --> U13
    CO --> U14
    ADM --> U15
    AUD --> U16
    DG --> U16
```

## 3.2 Diagramme de classes du domaine (cœur stock et demandes)

```mermaid
classDiagram
    class Organization { +code; +name; +org_type }
    class Site { +code; +name; +province_id }
    class Warehouse { +code; +warehouse_type; +is_frozen }
    class Product { +code; +name; +unit; +is_perishable; +is_lot_tracked; +min_shelf_life_days }
    class StockLot { +lot_number; +expiry_date; +unit_cost; +status }
    class StockBalance { +qty_physical; +qty_reserved; +qty_blocked; +version; +qty_available() }
    class StockMovement { +movement_type; +direction; +quantity; +reversal_of_id; +client_op_id }
    class StockReservation { +quantity; +status; +priority; +expires_at }
    class LogisticsRequest { +number; +status; +priority; +allow_partial }
    class RequestItem { +qty_requested; +qty_approved; +qty_reserved; +qty_shipped; +qty_received }
    class Asset { +inventory_number; +serial_number; +status }
    class AssetAssignment { +assigned_at; +returned_at }
    class EmergencyOperation { +code; +hazard; +status }

    Organization "1" --> "*" Site
    Site "1" --> "*" Warehouse
    Product "1" --> "*" StockLot
    Warehouse "1" --> "*" StockBalance
    StockLot "1" --> "*" StockBalance
    StockBalance "1" --> "*" StockMovement : alimenté par
    StockBalance "1" --> "*" StockReservation
    LogisticsRequest "1" --> "*" RequestItem
    RequestItem "1" --> "*" StockReservation
    EmergencyOperation "1" --> "*" LogisticsRequest
    Asset "1" --> "*" AssetAssignment
```

**Choix structurant :** le solde est tenu **par lot et par entrepôt** (`stock_balances.lot_id`). Un produit non suivi par lot possède un lot technique unique `SANS-LOT`. Le solde par produit est une agrégation (`v_stock_by_product`). C'est ce qui rend exacts FEFO, les blocages et les rappels de lots.

## 3.3 Séquence : traitement d'une demande logistique

```mermaid
sequenceDiagram
    autonumber
    actor D as Demandeur
    actor C as Chef de service
    actor R as Resp. logistique
    participant API as API SIGLS
    participant WF as Workflow
    participant STK as StockService
    participant DB as PostgreSQL
    actor G as Gestionnaire stock

    D->>API: POST /requests (brouillon) puis POST /requests/{id}/submit
    API->>WF: démarrer le circuit (type, montant, urgence)
    WF-->>C: notification « à valider »
    C->>API: POST /requests/{id}/decisions (APPROUVE, niveau 1)
    API->>WF: niveau suivant
    WF-->>R: notification « à arbitrer »
    R->>API: GET /requests/{id}/availability
    API->>STK: proposer une allocation FEFO par entrepôt
    STK->>DB: fefo_candidates(produit, entrepôt, date)
    DB-->>STK: lots triés par péremption
    STK-->>R: proposition (lignes servies, ruptures)
    R->>API: POST /requests/{id}/decisions (APPROUVE final + allocation)
    API->>STK: reserve(allocation)
    STK->>DB: BEGIN ; reserve_fefo() par ligne ; COMMIT
    alt toutes les lignes couvertes
        STK-->>API: réservations créées
        API-->>G: bon de préparation généré
    else stock modifié entre-temps
        DB-->>STK: STOCK_INSUFFISANT (ROLLBACK complet)
        STK-->>API: 409 STOCK_CHANGED + nouvelle proposition
        API-->>R: ré-arbitrer
    end
    G->>API: POST /requests/{id}/ship (lots scannés)
    API->>STK: consommer les réservations, mouvements SORTIE_DEMANDE
    D->>API: POST /requests/{id}/receipt (quantités reçues)
    API->>WF: clôture ou écart signalé
```

## 3.4 Séquence : synchronisation hors ligne

```mermaid
sequenceDiagram
    autonumber
    participant UI as PWA (UI)
    participant IDB as IndexedDB (outbox)
    participant SW as Service Worker
    participant API as API /sync
    participant DB as PostgreSQL

    UI->>IDB: enregistrer l'opération {client_op_id, type, payload, base_version}
    UI-->>UI: afficher « En attente de synchronisation »
    SW->>SW: détection de connexion (événement online + GET /health)
    SW->>API: POST /sync/push [op1, op2, ...] (ordre de création)
    loop pour chaque opération
        API->>DB: SELECT sync_operations WHERE client_op_id (idempotence)
        alt déjà traitée
            API-->>SW: résultat mémorisé
        else nouvelle
            API->>DB: transaction métier + INSERT sync_operations
            API-->>SW: ACCEPTEE | REJETEE(code) | CONFLIT(détail)
        end
    end
    SW->>IDB: mettre à jour le statut de chaque opération
    SW->>API: GET /sync/pull?cursor=n
    API-->>SW: changements (change_feed) + nouveau curseur
    SW->>IDB: appliquer et avancer le curseur
    SW-->>UI: signaler les conflits à résoudre
```

## 3.5 Diagrammes d'états

### Demande logistique

```mermaid
stateDiagram-v2
    [*] --> BROUILLON
    BROUILLON --> SOUMISE: soumettre
    BROUILLON --> ANNULEE: annuler
    SOUMISE --> EN_VALIDATION: prise en charge
    SOUMISE --> ANNULEE: annuler
    EN_VALIDATION --> EN_VALIDATION: niveau suivant
    EN_VALIDATION --> REJETEE: rejeter (motif)
    EN_VALIDATION --> BROUILLON: renvoyer pour correction
    EN_VALIDATION --> APPROUVEE: validation finale + réservation
    APPROUVEE --> EN_PREPARATION: début de préparation
    APPROUVEE --> ANNULEE: annuler (libère les réservations)
    EN_PREPARATION --> EXPEDIEE: expédier (sorties)
    EXPEDIEE --> LIVREE: confirmer la réception
    LIVREE --> PARTIELLEMENT_SERVIE: reliquat en attente
    PARTIELLEMENT_SERVIE --> EN_PREPARATION: reliquat disponible
    LIVREE --> CLOTUREE: contrôle et clôture
    PARTIELLEMENT_SERVIE --> CLOTUREE: reliquat abandonné
    REJETEE --> [*]
    ANNULEE --> [*]
    CLOTUREE --> [*]
```

Ces transitions sont aussi codées dans la table `request_transitions` et vérifiées par trigger.

### Équipement

```mermaid
stateDiagram-v2
    [*] --> DISPONIBLE: réception et inventaire
    DISPONIBLE --> AFFECTE: bon d'affectation
    AFFECTE --> DISPONIBLE: retour
    DISPONIBLE --> EN_PANNE: déclaration de panne
    AFFECTE --> EN_PANNE: déclaration de panne
    EN_PANNE --> EN_REPARATION: ticket pris en charge
    EN_REPARATION --> DISPONIBLE: réparation validée
    EN_REPARATION --> AFFECTE: réparation validée (affectation conservée)
    EN_REPARATION --> REFORME: irréparable, PV de réforme
    DISPONIBLE --> REFORME: PV de réforme
    REFORME --> [*]
```

### Lot de stock

```mermaid
stateDiagram-v2
    [*] --> QUARANTAINE: réception (contrôle qualité requis)
    [*] --> LIBERE: réception (sans contrôle)
    QUARANTAINE --> LIBERE: contrôle conforme
    QUARANTAINE --> REJETE: non conforme
    LIBERE --> BLOQUE: rappel, alerte qualité
    BLOQUE --> LIBERE: levée du blocage
    LIBERE --> EXPIRE: job nocturne
    BLOQUE --> EXPIRE: job nocturne
    EXPIRE --> DETRUIT: PV de destruction
    REJETE --> DETRUIT: PV de destruction
    LIBERE --> EPUISE: solde nul partout
    DETRUIT --> [*]
    EPUISE --> [*]
```

### Mission véhicule

```mermaid
stateDiagram-v2
    [*] --> DEMANDEE
    DEMANDEE --> PLANIFIEE: véhicule et chauffeur affectés
    DEMANDEE --> REJETEE
    PLANIFIEE --> EN_COURS: départ (km, carburant)
    PLANIFIEE --> ANNULEE
    EN_COURS --> TERMINEE: retour (km, carburant)
    TERMINEE --> CLOTUREE: contrôle de consommation
    CLOTUREE --> [*]
```
