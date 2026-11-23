# Lancer SIGLS sur un PC Windows, sans ligne de commande

*English version below.*

## Ce qu'il faut une seule fois

1. **Docker Desktop** installé : <https://www.docker.com/products/docker-desktop/>.
2. **Git** installé : <https://git-scm.com/download/win>.
3. Le dépôt cloné, par exemple dans `D:\vide\logistiCousp`.

## Démarrer

Dans le dossier du dépôt, double-cliquez sur **`demarrer-sigls.bat`**.

Le script fait tout, dans l'ordre :

1. il lance Docker Desktop s'il est fermé et attend qu'il soit prêt ;
2. il récupère la dernière version de l'application (`git pull`), sauf si des
   fichiers ont été modifiés à la main ou s'il n'y a pas d'Internet : la
   version actuelle est alors lancée ;
3. au tout premier lancement, il choisit des ports libres et les note dans le
   fichier `.env` (par exemple 3010 si 3000 est déjà pris) ;
4. il démarre les conteneurs ; l'API applique seule les migrations de la base
   et crée les données de démonstration ;
5. il attend que l'application réponde, puis ouvre le navigateur sur la page
   de connexion.

Le premier lancement prend plusieurs minutes (téléchargement et installation).
Les suivants prennent 1 à 2 minutes.

**Compte de démonstration** : `admin@sigls.local`, mot de passe
`change-me-dev-only`. Après 5 erreurs, le compte est bloqué 15 minutes.

Vous pouvez fermer la fenêtre noire : SIGLS continue de tourner.

## Arrêter

Double-cliquez sur **`arreter-sigls.bat`**. Les données sont conservées et
retrouvées au prochain démarrage.

## En cas de problème

| Message | Que faire |
| --- | --- |
| « Docker Desktop n'est pas installé » | Installer Docker Desktop, puis relancer. |
| « Docker Desktop ne répond pas » | Ouvrir Docker Desktop à la main, attendre l'icône verte, relancer. |
| « Docker Compose a échoué » / port déjà pris | Supprimer le fichier `.env` du dossier et relancer : de nouveaux ports libres sont choisis. |
| « Mise à jour ignorée » | Des fichiers ont été modifiés à la main. L'ancienne version tourne ; demander de l'aide pour la mise à jour. |
| L'application ne répond pas après 20 minutes | Dans le dossier, ouvrir un terminal et taper `docker compose logs backend`, puis transmettre le message. |

L'adresse de l'application est affichée à la fin du démarrage
(par exemple `http://localhost:3010/fr/login`, ou `/en/login` en anglais).

---

# Running SIGLS on a Windows PC, no command line

**Once:** install Docker Desktop and Git, and clone the repository.

**Start:** double-click **`demarrer-sigls.bat`** in the repository folder. It
starts Docker Desktop if needed, pulls the latest version (skipped if files
were edited locally or there is no Internet), picks free ports on first run
(saved in `.env`), starts the containers (the API runs database migrations and
creates demo data by itself), waits for the app, then opens the login page in
your browser. Demo account: `admin@sigls.local` / `change-me-dev-only`.

**Stop:** double-click **`arreter-sigls.bat`**. Data is kept.

**Port conflict:** delete `.env` and start again; new free ports are chosen.
