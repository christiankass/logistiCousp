#!/usr/bin/env bash
# Démarrage de l'API en développement : dépendances, clé, migrations, puis serveur.
set -euo pipefail
cd /app

if [ ! -f vendor/autoload.php ]; then
  composer install --no-interaction --prefer-dist
fi

if [ ! -f .env ]; then
  cp .env.example .env
fi
if ! grep -q '^APP_KEY=base64' .env; then
  php artisan key:generate --force
fi

if [ "${SIGLS_RUN_MIGRATIONS:-1}" = "1" ]; then
  until pg_isready -h "${DB_HOST}" -p "${DB_PORT:-5432}" -U "${DB_OWNER_USERNAME}" >/dev/null 2>&1; do
    echo "En attente de PostgreSQL… / Waiting for PostgreSQL…"
    sleep 1
  done
  php artisan migrate --database=pgsql_owner --force
  # Données de démonstration (INSP, COUSP, compte admin@sigls.local),
  # seulement en développement. Le seeder ne crée rien en double.
  if [ "${APP_ENV:-local}" = "local" ] && [ "${SIGLS_SEED:-1}" = "1" ]; then
    php artisan db:seed --database=pgsql_owner --force
  fi
fi

exec "$@"
