#!/usr/bin/env bash
# Rôles PostgreSQL de SIGLS (exécuté au premier démarrage du conteneur).
#  - POSTGRES_USER (sigls) : propriétaire des tables, utilisé pour les migrations ;
#  - sigls_app : rôle de l'API, non propriétaire, soumis à la RLS.
set -euo pipefail

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<SQL
CREATE ROLE ${SIGLS_APP_USER:-sigls_app} LOGIN PASSWORD '${SIGLS_APP_PASSWORD:-sigls_app}';
GRANT ${SIGLS_APP_USER:-sigls_app} TO ${POSTGRES_USER};
CREATE DATABASE ${POSTGRES_DB}_test OWNER ${POSTGRES_USER};
SQL
