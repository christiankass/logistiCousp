# 5. Algorithmes métier

Cette section raffine les algorithmes de la note fonctionnelle sur trois points critiques : FEFO, la réservation transactionnelle et la synchronisation hors ligne. Elle reprend aussi les autres algorithmes métier. Les fonctions PL/pgSQL `fefo_candidates`, `reserve_fefo`, `expire_reservations` et `expire_lots` du schéma en sont l'implémentation de référence, et elles sont testées.

## 5.1 Allocation FEFO (First Expired, First Out)

### Règles

1. Un lot n'est candidat que s'il est LIBERE, avec un disponible strictement positif.
2. Il est exclu s'il expire avant `date_livraison_prévue + min_shelf_life_days` du produit. On ne doit pas livrer à Bunia un produit qui expire avant d'y arriver.
3. Les lots sont triés par date de péremption croissante. Les lots sans date viennent en dernier, et en cas d'égalité le lot le plus ancien passe d'abord (`lot_id`).
4. L'agent peut **dévier** de la proposition, par exemple quand le lot proposé est inaccessible au fond du magasin. La déviation est alors motivée et tracée (`reason` du mouvement), et elle déclenche un indicateur « taux de respect FEFO ».

### Pseudo-code

```
FONCTION ALLOUER_FEFO(produit, entrepot, quantite, date_livraison)
  SI quantite <= 0 ALORS ERREUR "Quantité invalide"
  date_limite ← date_livraison + produit.min_shelf_life_days
  candidats ← lots de (produit, entrepot)
               OÙ lot.statut = LIBERE
               ET disponible(lot) > 0
               ET (lot.peremption EST NULLE OU lot.peremption >= date_limite)
               TRIÉS PAR peremption ASC (NULL en dernier), lot_id ASC
  allocation ← []
  reste ← quantite
  POUR CHAQUE lot DANS candidats TANT QUE reste > 0
      prise ← MIN(disponible(lot), reste)
      allocation.ajouter(lot, prise)
      reste ← reste − prise
  FIN POUR
  RETOURNER (allocation, reste)        // reste > 0 = rupture partielle
FIN

disponible(lot) = physique − réservé − bloqué
```

Complexité : O(n log n) sur le nombre de lots du produit dans l'entrepôt. En pratique n < 20, et l'index sur `expiry_date` suffit.

### Choix de l'entrepôt source (multi-entrepôts)

Quand plusieurs entrepôts peuvent servir une demande, la proposition faite au responsable logistique classe les entrepôts dans cet ordre :

1. L'entrepôt préféré de la demande, s'il couvre la totalité.
2. Les entrepôts de la même province qui couvrent la totalité, du plus proche au plus éloigné. La distance utilise les coordonnées des sites, ou une matrice de temps de trajet paramétrable.
3. Les entrepôts centraux.
4. Sinon, une proposition fractionnée : on prend le maximum dans l'entrepôt qui en a le plus, et ainsi de suite. Chaque fraction devient une ligne de transfert ou d'expédition.

Le choix final reste humain. Le système propose, le responsable logistique décide.

## 5.2 Réservation transactionnelle (tout ou rien)

### Problème

Deux valideurs approuvent au même moment deux demandes qui portent sur le même lot. Sans précaution, chacun lit un disponible de 100 et réserve 80. La note fonctionnelle l'exigeait explicitement : une demande ne doit jamais rester partiellement réservée si une ligne échoue.

### Solution retenue

Le verrouillage est pessimiste, ligne de solde par ligne de solde, dans une transaction unique par demande, avec un ordre de verrouillage déterministe.

```
FONCTION APPROUVER_ET_RESERVER(demande, allocation_validee, valideur)
  DEBUT TRANSACTION (READ COMMITTED)
    verrouiller demande (SELECT … FOR UPDATE)
    SI demande.version ≠ version_vue_par_valideur ALORS
        ANNULER ; RETOURNER 409 DEMANDE_MODIFIEE
    SI demande.statut ≠ EN_VALIDATION OU étape_courante ≠ étape_du_valideur ALORS
        ANNULER ; RETOURNER 409 ETAT_INVALIDE

    // ordre global : (entrepot_id, product_id, lot_id) croissant
    // → deux transactions concurrentes verrouillent dans le même ordre : pas d'interblocage
    POUR CHAQUE ligne DANS trier(demande.lignes, par entrepot_id, product_id)
        qte ← allocation_validee[ligne]
        SI qte = 0 ALORS CONTINUER
        reserve_fefo(ligne, entrepot, qte, valideur, ttl, priorite)
            // verrouille les soldes du produit (FOR UPDATE, ORDER BY lot_id)
            // relit le disponible APRÈS verrou
            // insère les réservations ; le trigger met à jour qty_reserved
            // lève STOCK_INSUFFISANT si non couvert
    FIN POUR

    enregistrer approbation(valideur, APPROUVE)
    demande.statut ← APPROUVEE
  VALIDER TRANSACTION
  émettre événement RequestApproved (après commit)
  RETOURNER 200

  SUR ERREUR STOCK_INSUFFISANT :
    ANNULER TRANSACTION            // aucune réservation partielle ne subsiste
    nouvelle_proposition ← ALLOUER_FEFO(...) pour chaque ligne (lecture hors transaction)
    RETOURNER 409 STOCK_CHANGED + nouvelle_proposition

  SUR ERREUR serialization / deadlock (40001, 40P01) :
    ANNULER ; réessayer jusqu'à 3 fois avec attente aléatoire (50 à 200 ms)
FIN
```

**Service partiel.** Si `allow_partial` est vrai, ou si le valideur l'a coché, l'allocation validée peut être inférieure à la demande. Les reliquats créent alors des besoins d'approvisionnement (`purchase_request_items.request_item_id`) après le commit. La règle « tout ou rien » s'applique toujours à l'allocation **validée**.

**Pourquoi pas un verrou optimiste seul ?** Un conflit sur un produit très demandé en période d'épidémie ferait échouer les approbations à répétition. Le verrou pessimiste sur quelques lignes de solde coûte quelques millisecondes et garantit que l'approbation passe ou échoue une seule fois. La colonne `version` reste utilisée pour les modifications concurrentes de la demande elle-même, et pour la synchronisation.

**Priorité d'urgence (RG-50).** Quand une demande liée à une opération d'urgence ne trouve pas assez de stock, le coordonnateur peut lancer `PREEMPTER(produit, entrepot, qte)`. Dans la même transaction, cette opération libère des réservations ordinaires encore ACTIVE (priorité > 1, les plus récentes d'abord), réserve pour l'urgence, notifie les demandeurs concernés et remet leurs demandes en arbitrage. Une réservation déjà en préparation (bon de préparation imprimé) n'est jamais préemptée.

### Expédition et réception

```
FONCTION EXPEDIER(demande, lignes_scannees)
  DEBUT TRANSACTION
    POUR CHAQUE (lot, qte) DANS lignes_scannees
        res ← réservation ACTIVE de la ligne sur ce lot (FOR UPDATE)
        SI lot scanné ≠ lot réservé ALORS
            // déviation FEFO : libérer res, réserver le lot scanné, motif obligatoire
        res.statut ← CONSOMMEE              // trigger : réservé −= qte
        INSERER mouvement SORTIE_DEMANDE −qte  // trigger : physique −= qte
        ligne.qty_shipped += qte
    créer l'expédition (shipments) ; demande.statut ← EXPEDIEE
  VALIDER
FIN

FONCTION CONFIRMER_RECEPTION(demande, quantites_recues)
  POUR CHAQUE ligne : ligne.qty_received ← reçu
     SI reçu < expédié : créer un écart (perte en transit, motif obligatoire, notification)
  demande.statut ← LIVREE, puis CLOTUREE ou PARTIELLEMENT_SERVIE selon les reliquats
FIN
```

### Jobs planifiés

| Job | Fréquence | Effet |
| --- | --- | --- |
| `expire_reservations()` | Toutes les 15 min | Libère les réservations dépassées (RG-22) et notifie le responsable logistique |
| `expire_lots()` | Chaque nuit à 00:30, heure du site | Passe les lots expirés en EXPIRE (RG-15) |
| Alertes de stock | Toutes les heures | Lit `v_stock_alerts` et crée des notifications, dédoublonnées par `dedup_key` |
| Échéances véhicules | Chaque jour | Signale les assurances et contrôles techniques qui expirent dans moins de 30 jours (RG-44) |
| Maintenance préventive | Chaque jour | Crée les tickets dont `next_due_at` ou `next_due_km` est atteint |

## 5.3 Synchronisation hors ligne et conflits

### Ce qui est autorisé hors ligne

| Catégorie | Exemples | Hors ligne |
| --- | --- | --- |
| Lecture | Fiches produits, soldes au dernier pull, équipements, missions affectées | Oui (données datées « au JJ/MM HH:MM ») |
| Création de brouillons | Demande logistique, déclaration de panne, relevé de carburant, comptage d'inventaire | Oui, mis en file |
| Opérations à effet sur le stock | Réception, sortie, transfert, ajustement | Saisie possible, **mais l'opération reste « en attente » et n'a aucun effet tant que le serveur ne l'a pas acceptée** |
| Validations | Approbation d'une demande ou d'un achat, réforme | Non : connexion requise (séparation des tâches, état à jour) |
| Affectations critiques | Affectation d'un équipement ou d'un véhicule | Non |

### Modèle : outbox côté client, journal idempotent côté serveur

Chaque opération est stockée dans IndexedDB :

```json
{
  "client_op_id": "8f0d…-uuid-v7",
  "device_id": "…",
  "op_type": "stock.receive",
  "payload": { "warehouse_id": 3, "lines": [ … ] },
  "base_version": { "stock_balances:812": 41 },
  "client_created_at": "2026-11-19T08:12:00+01:00",
  "status": "PENDING"
}
```

```
FONCTION SYNC_PUSH(operations)              // côté serveur
  POUR CHAQUE op DANS operations (ordre client_created_at)
    SI sync_operations[op.client_op_id] existe ALORS
        renvoyer le résultat mémorisé ; CONTINUER        // idempotence : un renvoi ne double jamais
    vérifier : appareil non révoqué, utilisateur actif, permission ET périmètre ACTUELS
    DEBUT TRANSACTION
      résultat ← EXECUTER_REGLES_METIER(op)              // mêmes services que l'API en ligne
      INSERER sync_operations(op, résultat)
    VALIDER
    renvoyer résultat
  FIN POUR
FIN
```

L'identifiant `client_op_id` (UUID v7, trié dans le temps) est aussi posé sur l'entité créée (`stock_movements.client_op_id`, `logistics_requests.client_op_id`, `fuel_records.client_op_id`). La contrainte UNIQUE en base rend un double enregistrement impossible, même si deux requêtes arrivent en parallèle.

### Classification des conflits

| Situation | Exemple | Traitement |
| --- | --- | --- |
| Création indépendante | Nouvelle demande, relevé de carburant, déclaration de panne | **Toujours acceptée**, sans conflit possible |
| Ajout cumulatif | Réception de marchandises | Acceptée si le bon de commande l'autorise encore (RG-31). Sinon CONFLIT `PO_DEPASSE` |
| Décrément de stock | Sortie, transfert, ajustement négatif | Revalidée contre le disponible **actuel** du serveur. Elle est acceptée si elle est couverte, même si `base_version` a changé : le stock n'est pas une valeur qu'on écrase, c'est un compteur. Sinon CONFLIT `STOCK_INSUFFISANT`, avec le disponible actuel |
| Modification d'une entité partagée | Brouillon de demande modifié sur deux appareils | Verrou optimiste. Si `base_version` ≠ version serveur, CONFLIT `VERSION`, avec les deux versions |
| Changement d'état devenu impossible | Annuler une demande déjà expédiée | REJETEE `ETAT_INVALIDE` |
| Droits perdus entre-temps | Utilisateur muté, entrepôt retiré de son périmètre | REJETEE `PERMISSION` |
| Comptage d'inventaire | Deux agents comptent le même lot | Les deux comptages sont conservés. Un écart entre eux crée un CONFLIT, que le responsable d'entrepôt tranche |

Les principes de résolution sont les suivants :

1. Le serveur ne fusionne jamais silencieusement des quantités.
2. Le « dernier qui écrit gagne » est interdit pour toute donnée de stock ou d'affectation.
3. Un conflit apparaît dans un écran « À résoudre » de la PWA. L'utilisateur peut corriger et renvoyer (avec un nouveau `client_op_id` lié à l'original), abandonner, ou transmettre à son responsable.
4. Une opération en attente depuis plus de 72 h déclenche une alerte au responsable du site.

### Pull incrémental

```
GET /sync/pull?cursor=<seq>&limit=500
→ { changes: [ {entity, id, op, data} … ], next_cursor, has_more }
```

Le curseur est `change_feed.seq`, monotone et alimenté par le trigger d'audit. Le serveur filtre par organisation et par périmètre de l'utilisateur. Le client ne reçoit que ce dont il a besoin : référentiels, soldes de ses entrepôts, ses demandes, ses missions.

Le premier chargement est un instantané compressé. Pour un entrepôt de 2 000 références, il doit rester sous 5 Mo en 3G.

### Nœud local

Le nœud local n'exécute **pas** de règles métier. Il met en cache les réponses GET (référentiels) et sert de relais store-and-forward pour `/sync/push` : il accepte, persiste sur disque et transmet dès que la liaison revient. Les opérations restent donc « en attente » pour le client jusqu'à l'accusé du serveur central.

## 5.4 Inventaire physique

```
OUVRIR_INVENTAIRE(entrepot, type)
  vérifier qu'aucun inventaire n'est ouvert (index unique)
  SI type = COMPLET : entrepot.is_frozen ← VRAI          // sorties bloquées (RG-17)
  photographier les soldes : inventory_lines.qty_theoretical ← qty_physical
COMPTER(ligne, qte, agent)                               // possible hors ligne
CLOTURER(inventaire, valideur ≠ créateur)
  POUR CHAQUE ligne AVEC écart = compté − théorique ≠ 0
     écart > 0 : mouvement AJUSTEMENT_POSITIF ; écart < 0 : AJUSTEMENT_NEGATIF
     motif obligatoire ; valeur de l'écart = |écart| × coût moyen
  entrepot.is_frozen ← FAUX
  SI valeur totale des écarts > seuil : validation du responsable financier exigée
```

## 5.5 Équipements

```
AFFECTER(asset, beneficiaire, valideur)
  TRANSACTION
    asset FOR UPDATE ; exiger statut = DISPONIBLE
    INSERER asset_assignments (index unique : une seule affectation active)
    asset.statut ← AFFECTE ; INSERER asset_events(AFFECTATION)
    générer le bon d'affectation (PDF, numéro unique), à signer par le bénéficiaire
DECLARER_PANNE(asset, description)
  ticket.previous_asset_status ← asset.statut ; asset.statut ← EN_PANNE
VALIDER_REPARATION(ticket)
  asset.statut ← ticket.previous_asset_status (DISPONIBLE ou AFFECTE)   // RG-45
REFORMER(asset, pv)
  exiger approved_by ≠ proposed_by ; clôturer l'affectation active ; asset.statut ← REFORME (définitif)
```

## 5.6 Missions et carburant

```
PLANIFIER_MISSION(mission, vehicule, chauffeur, periode)
  exiger : vehicule.statut ∈ {DISPONIBLE} ; assurance et contrôle technique valides sur toute la période (RG-44)
           permis du chauffeur valide ; catégorie de permis compatible
  UPDATE missions SET statut = PLANIFIEE …
     // la contrainte d'exclusion refuse tout chevauchement (RG-42) → 409 VEHICULE_INDISPONIBLE
DEMARRER : odometer_start ≥ vehicule.current_odometer_km, sinon motif obligatoire
TERMINER : odometer_end ≥ odometer_start ; vehicule.current_odometer_km ← odometer_end
```

**Consommation.** On utilise la méthode plein à plein, plus fiable que la jauge.

```
Pour deux pleins complets successifs P1 (km1) et P2 (km2) :
    consommation_L_100 = (somme des litres versés après P1 jusqu'à P2 inclus) / (km2 − km1) × 100
Moyenne glissante du véhicule = moyenne des 5 derniers intervalles
Alerte d'anomalie si |consommation − moyenne| / moyenne > 30 %   (RG-43)
Coût carburant d'une mission = litres imputés à la mission × prix unitaire (CDF), converti en USD au taux du jour
```

## 5.7 Indicateurs du tableau de bord

| Indicateur | Formule | Source |
| --- | --- | --- |
| Taux de disponibilité du stock | Références actives avec disponible > 0 / références actives suivies dans l'entrepôt | `v_stock_by_product` |
| Taux de rupture | Références à disponible = 0 / références actives suivies | `v_stock_by_product` |
| Valeur des lots proches de la péremption | Somme de qty × coût des lots expirant dans moins de 90 jours | `v_stock_by_lot` |
| Taux de satisfaction des demandes | Somme de qty_received / somme de qty_approved, sur les demandes clôturées de la période | `request_items` |
| Délai moyen de traitement | Moyenne de (livraison − soumission) | `request_status_history` |
| Taux de respect FEFO | Sorties sans déviation / sorties de produits périssables | `stock_movements` |
| Disponibilité du parc | Véhicules DISPONIBLE ou EN_MISSION / véhicules non réformés | `vehicles` |
| Consommation moyenne | L/100 km par véhicule et par type | `fuel_records` |
| Taux de maintenance | Équipements EN_PANNE ou EN_REPARATION / équipements non réformés | `assets` |
| Coût logistique | Achats reçus + carburant + maintenance (main-d'œuvre + pièces), sur la période | Plusieurs tables |

Chaque indicateur se filtre par période, province, site, entrepôt, direction et catégorie.
