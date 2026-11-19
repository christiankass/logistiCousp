# 1. Périmètre et exigences fonctionnelles

SIGLS couvre neuf modules métier posés sur un socle commun. Chaque organisation active les modules dont elle a besoin.

Les règles de gestion (RG) ci-dessous sont normatives. Chacune se traduit en contraintes de base de données, en contrôles côté serveur et en tests d'acceptation. Les RG déjà garanties par le schéma sont vérifiées par `database/tests/smoke_test.sql`.

## 1.1 Modules et phases de livraison

| Code | Module | INSP | COUSP | Phase |
| --- | --- | --- | --- | --- |
| SOC | Socle : identité, rôles, périmètres, workflow, notifications, audit | Oui | Oui | 1 |
| REF | Référentiel : organisations, provinces, sites, directions, entrepôts, produits | Oui | Oui | 1 |
| STK | Stocks, lots, péremptions, inventaires, transferts | Oui | Oui | 1 |
| BI | Tableaux de bord, indicateurs, exports | Oui | Oui | 1 (base), puis 4 |
| DEM | Demandes logistiques et circuit de validation | Oui | Oui | 2 |
| ACH | Approvisionnement, fournisseurs, commandes, réceptions | Oui | Oui | 2 |
| PAT | Équipements, patrimoine, affectations, réforme | Oui | Oui | 2 |
| FLT | Parc automobile, missions, carburant | Oui | Oui | 3 |
| MNT | Maintenance corrective et préventive | Oui | Oui | 3 |
| URG | Opérations d'urgence, mobilisation, expéditions | Optionnel | Oui | 3 |

## 1.2 Acteurs et périmètres

Un rôle définit **ce que** l'utilisateur peut faire. Un périmètre définit **où** il peut le faire : organisation, province, site, entrepôt ou direction.

Un même utilisateur peut cumuler plusieurs couples rôle × périmètre. Exemple : gestionnaire de stock de l'entrepôt de Kinshasa, et demandeur pour sa direction.

| Rôle | Périmètre type | Permissions clés |
| --- | --- | --- |
| Administrateur système | Plateforme | Configuration, comptes, modules, référentiels. Aucune opération de stock |
| Directeur général | Organisation | Validation stratégique, achats au-delà du seuil haut, tableaux de bord |
| Coordonnateur COUSP | Organisation COUSP | Ouverture et pilotage des opérations d'urgence, validation accélérée |
| Responsable logistique | Organisation ou province | Analyse des demandes, choix de l'entrepôt source, transferts entre sites |
| Gestionnaire de stock | Entrepôt | Réceptions, sorties, inventaires, ajustements soumis à validation |
| Responsable d'entrepôt | Entrepôt | Validation des ajustements et des inventaires de son entrepôt |
| Agent logistique | Entrepôt ou site | Préparation, chargement, livraison, saisie sur le terrain |
| Responsable financier | Organisation | Validation budgétaire des achats, consultation des coûts |
| Auditeur | Organisation | Lecture seule de tout, y compris le journal d'audit |
| Chef de service | Direction | Premier niveau de validation des demandes de sa direction |
| Demandeur | Direction ou site | Création et suivi de ses demandes, confirmation de réception |
| Technicien | Site | Traitement des tickets de maintenance qui lui sont affectés |
| Chauffeur | Site | Missions affectées, relevés de kilométrage et de carburant |

## 1.3 Règles de gestion

Abréviations : **[BD]** = la règle est garantie par la base de données. **[TEST]** = elle est couverte par le test de fumée.

### Socle

- **RG-01** Un utilisateur ne voit et ne modifie que ce qui relève de ses périmètres. Un périmètre province inclut tous les sites et entrepôts de la province.
- **RG-02** Un même utilisateur ne peut pas créer et valider la même pièce (demande, ajustement, bon de commande). [BD] pour les inventaires, les bons de commande et les réformes.
- **RG-03** Toute opération d'écriture produit une entrée d'audit : qui, quoi, quand, d'où, valeur avant et après. [BD][TEST]
- **RG-04** Les circuits de validation se paramètrent par organisation, type de pièce et seuil de montant.
- **RG-05** Un compte inactif depuis 90 jours est suspendu. La désactivation d'un compte ne supprime jamais son historique.
- **RG-06** L'application est entièrement bilingue, en français et en anglais. Chaque utilisateur choisit sa langue (`users.preferred_locale`) et peut en changer à tout moment. Les libellés de référentiel (modules, rôles, unités, catégories, produits) exigent les deux langues [BD][TEST]. Les statuts, motifs et types sont stockés comme codes et traduits à l'affichage. Les notifications, les e-mails, les PDF (bons, PV) et les exports sont produits dans la langue du destinataire, et un document officiel peut être imprimé dans l'une ou l'autre langue.

### Stocks

- **RG-10** Stock disponible = stock physique − stock réservé − stock bloqué. Un lot non libéré ou expiré a un disponible nul. [BD][TEST]
- **RG-11** Un mouvement validé est immuable. Une erreur se corrige par un mouvement d'annulation lié au mouvement d'origine, une seule fois par mouvement. [BD][TEST]
- **RG-12** Un produit périssable est obligatoirement suivi par lot et porte une date de péremption. [BD]
- **RG-13** Les sorties suivent FEFO. Un lot expiré n'est jamais proposé, pas plus qu'un lot dont la durée de vie résiduelle est inférieure au minimum du produit. [BD][TEST]
- **RG-14** Un solde physique ne peut jamais devenir négatif. [BD][TEST]
- **RG-15** Chaque nuit, les lots expirés passent au statut EXPIRE, et une alerte est émise. [BD][TEST]
- **RG-16** Un transfert entre entrepôts se fait en deux temps : l'expédition (sortie) puis la réception (entrée). Tout écart est tracé comme perte en transit, avec un motif.
- **RG-17** Pendant un inventaire, l'entrepôt est gelé en sortie. Les écarts produisent des ajustements soumis à la validation du responsable d'entrepôt. [BD]
- **RG-18** Les alertes sont tenues par produit et par entrepôt : sous le minimum (attention), à zéro (critique), lots qui expirent dans moins de N jours (N vaut 90 par défaut).
- **RG-19** La valorisation se fait au coût moyen pondéré par solde. Le prix d'achat de chaque lot est conservé.

### Demandes

- **RG-20** Les statuts possibles sont BROUILLON, SOUMISE, EN_VALIDATION, APPROUVEE, EN_PREPARATION, EXPEDIEE, LIVREE, PARTIELLEMENT_SERVIE, CLOTUREE, REJETEE et ANNULEE. Seules les transitions autorisées sont acceptées, et chacune est historisée avec son auteur et son motif. [BD][TEST]
- **RG-21** La réservation se fait à l'approbation finale, dans une transaction unique. C'est tout ou rien par demande, sauf si le valideur choisit explicitement un service partiel. [BD][TEST]
- **RG-22** Une réservation non prélevée expire après un délai paramétrable (7 jours par défaut, 48 h en urgence) et libère le stock. [TEST]
- **RG-23** La sortie définitive est enregistrée à l'expédition. La confirmation de réception par le bénéficiaire clôture la livraison et signale les écarts. [TEST]
- **RG-24** Une ligne en rupture génère un besoin d'approvisionnement lié à la demande. Elle ne bloque pas les autres lignes si le service partiel est accepté.

### Achats

- **RG-30** Au-delà d'un seuil paramétré, trois offres au minimum sont exigées avant d'émettre le bon de commande. Une seule offre peut être retenue, et ce choix doit être motivé. [BD]
- **RG-31** Une réception ne peut pas dépasser la quantité commandée restante, sauf avenant validé. [BD]
- **RG-32** Toute pièce justificative (facture, bon de livraison, PV) est stockée avec son empreinte SHA-256 et rattachée à l'opération. [BD]

### Patrimoine, flotte et maintenance

- **RG-40** Chaque équipement reçoit un numéro d'inventaire unique au format ORG-SITE-CAT-AAAA-NNNNN, et un QR code qui l'encode. [BD]
- **RG-41** Un équipement n'a qu'une affectation active à la fois. La réforme exige un PV validé et elle est définitive. [BD][TEST]
- **RG-42** Un véhicule ou un chauffeur ne peut pas être affecté à deux missions dont les périodes se chevauchent. [BD][TEST]
- **RG-43** Le kilométrage au retour doit être supérieur ou égal à celui du départ [BD]. Une consommation qui s'écarte de plus de 30 % de la moyenne du véhicule déclenche une alerte d'anomalie.
- **RG-44** Un véhicule dont l'assurance ou le contrôle technique a expiré est indisponible pour les missions.
- **RG-45** Un ticket de maintenance fait passer l'équipement en EN_PANNE. Sa clôture validée le remet dans son statut antérieur (DISPONIBLE ou AFFECTE).

### Urgences COUSP

- **RG-50** Une opération d'urgence active ouvre droit à un circuit de validation court (le coordonnateur seul). Elle donne aussi la priorité de réservation sur les demandes ordinaires non encore prélevées.
- **RG-51** Toute ressource mobilisée (stock, véhicule, équipe) est rattachée à l'opération, pour alimenter le rapport de fin d'intervention.
