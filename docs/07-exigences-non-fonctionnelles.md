# 7. Exigences non fonctionnelles

Chaque exigence a une cible mesurable et une méthode de vérification, pour être recettable. Les cibles chiffrées sont des propositions, à valider avec la direction informatique.

## 7.1 Sécurité et confidentialité

| ID | Exigence | Vérification |
| --- | --- | --- |
| ENF-S1 | Mots de passe hachés en argon2id, d'au moins 12 caractères, comparés à une liste de mots de passe compromis | Revue de code, test |
| ENF-S2 | Double facteur TOTP obligatoire pour ADMIN, DG, RESP_FIN et COORD_COUSP | Test d'acceptation |
| ENF-S3 | Verrouillage pendant 15 min après 5 échecs de connexion ; journal des connexions (`login_history`) | Test |
| ENF-S4 | Contrôle d'accès à trois niveaux : permission, périmètre, puis RLS en base | Tests d'autorisation automatisés : une matrice rôle × action × périmètre |
| ENF-S5 | TLS 1.2 au minimum partout, HSTS, en-têtes CSP stricts | Scan SSL Labs (note A) |
| ENF-S6 | Secrets hors du dépôt (variables d'environnement ou coffre), rotation annuelle | Revue |
| ENF-S7 | Pièces jointes chiffrées au repos, accessibles par URL signée de 5 min, avec un antivirus (ClamAV) au dépôt | Test |
| ENF-S8 | Couverture du Top 10 OWASP ; test d'intrusion externe avant la mise en production | Rapport de pentest |
| ENF-S9 | Données des appareils : IndexedDB purgée à la déconnexion ou à la révocation de l'appareil ; jeton révocable à distance | Test |

## 7.2 Traçabilité

| ID | Exigence |
| --- | --- |
| ENF-T1 | Toute écriture est auditée avec l'utilisateur, l'horodatage, l'IP, les valeurs avant et après, et l'identifiant de requête (RG-03) |
| ENF-T2 | Le journal d'audit est en ajout seul (trigger) et conservé 10 ans. Il est exportable pour l'auditeur |
| ENF-T3 | La chaîne complète d'un lot (réception, transferts, sorties, bénéficiaire) s'obtient en une requête, pour pouvoir gérer un rappel de lot en moins de 5 minutes |

## 7.3 Performance et capacité

| ID | Exigence | Cible |
| --- | --- | --- |
| ENF-P1 | Temps de réponse des opérations courantes (lecture d'un solde, création d'une demande) | p95 < 500 ms côté serveur |
| ENF-P2 | Approbation avec réservation d'une demande de 50 lignes | p95 < 2 s |
| ENF-P3 | Tableau de bord national | < 3 s (vues matérialisées) |
| ENF-P4 | Utilisateurs simultanés | 300 sans dégradation (test de charge k6) |
| ENF-P5 | Volumétrie | 10 ans de données sans refonte, grâce au partitionnement prévu (04 §4.6) |
| ENF-P6 | PWA en connexion lente (3G, 400 kbit/s) | Premier affichage < 5 s, puis navigation depuis le cache |

## 7.4 Disponibilité, sauvegarde et reprise

| ID | Exigence | Cible |
| --- | --- | --- |
| ENF-D1 | Disponibilité du serveur central | 99,5 % par mois, hors maintenance annoncée |
| ENF-D2 | Perte de données maximale (RPO) | 15 min (archivage WAL continu) |
| ENF-D3 | Temps de reprise (RTO) | 4 h, par bascule sur le réplica local |
| ENF-D4 | Sauvegardes | Complète chaque semaine, différentielle chaque jour, WAL en continu. Rétention de 35 jours, plus une sauvegarde mensuelle conservée un an. Une copie hors site, chiffrée |
| ENF-D5 | Test de restauration | Chaque mois, sur la pré-production, avec un procès-verbal |
| ENF-D6 | Mode dégradé | Sans le serveur central, la PWA reste utilisable en lecture et en saisie différée (05 §5.3) |

## 7.5 Connectivité et mobilité

- ENF-C1 : PWA installable sur Android 9 ou plus récent, et sur les navigateurs Chrome, Edge et Firefox des deux dernières versions.
- ENF-C2 : scan des QR codes et des codes-barres par la caméra (bibliothèque ZXing), sans matériel dédié. Les douchettes USB ou Bluetooth sont prises en charge comme un clavier.
- ENF-C3 : l'interface est utilisable d'une main sur un écran de 5 pouces pour les opérations terrain : réception, sortie, comptage, relevé de carburant.
- ENF-C4 : synchronisation automatique au retour de la connexion, et bouton « Synchroniser maintenant ». Le nombre d'opérations en attente est toujours visible.
- ENF-C5 : notifications par SMS en option pour les validations urgentes, quand l'e-mail n'est pas fiable.

## 7.6 Exploitation et qualité

- ENF-E1 : supervision des métriques applicatives et système (Prometheus) et des erreurs (GlitchTip), avec des alertes d'exploitation vers l'équipe informatique.
- ENF-E2 : déploiement par conteneurs, avec un script de mise à jour sans perte de données. Les migrations sont réversibles.
- ENF-E3 : couverture de tests automatisés d'au moins 80 % sur les modules STK et DEM. Les tests de concurrence sur la réservation sont obligatoires : 50 approbations parallèles sur un même lot, sans aucune sur-réservation.
- ENF-E4 : intégration continue sur chaque pull request (lint, tests, analyse statique PHPStan niveau 8, `npm audit`).
- ENF-E5 : documentation d'exploitation (installation, sauvegarde, restauration, rotation des secrets) et guide utilisateur par rôle.

## 7.7 Interopérabilité et conformité

- ENF-I1 : API REST documentée en OpenAPI 3.1.
- ENF-I2 : exports standard en CSV et XLSX. Un connecteur DHIS2 (consommations par structure) est prévu en phase 4.
- ENF-I3 : codification des produits compatible avec la liste nationale des médicaments essentiels et avec les GTIN GS1, quand ils sont disponibles.
- ENF-I4 : respect du cadre légal congolais sur la protection des données à caractère personnel. Les données personnelles sont limitées au nécessaire : noms, coordonnées professionnelles et matricules. Aucune donnée de patient n'est stockée dans SIGLS.
- ENF-I5 : interface **bilingue français et anglais**, exigée dès la phase 1 pour chaque écran, message d'erreur, notification, e-mail, PDF et export. Aucun texte affiché n'est écrit en dur. La CI vérifie que chaque clé de traduction existe dans les deux langues, et toute clé manquante fait échouer le build. Les dates, nombres et devises sont formatés selon la langue (par exemple `1 250,50 $US` en français, `US$1,250.50` en anglais). L'architecture reste prête pour d'autres langues (lingala, swahili).
