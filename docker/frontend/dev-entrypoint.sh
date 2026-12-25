#!/bin/sh
# Démarrage de la PWA en développement. node_modules vit dans un volume Docker,
# qui n'est pas renouvelé quand l'image change : on réinstalle les dépendances
# dès que package-lock.json diffère de celui de la dernière installation.
set -eu
cd /app

if ! cmp -s package-lock.json node_modules/.sigls-lock; then
  echo "Mise à jour des dépendances de la PWA… / Updating PWA dependencies…"
  npm ci
  cp package-lock.json node_modules/.sigls-lock
fi

exec "$@"
