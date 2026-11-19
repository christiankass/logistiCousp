#!/usr/bin/env bash
# Vérifie que les migrations Laravel produisent exactement le schéma de
# référence database/schema.sql (US-003), puis lance les tests de fumée sur
# la base migrée.
#
# Variables : PGHOST, PGPORT, PGUSER, PGPASSWORD (rôle autorisé à créer des
# bases). La base migrée doit être vierge (sans jeu de données) pour les tests
# de fumée. PG_DUMP permet d'utiliser le pg_dump du serveur (même version) au
# lieu de celui du poste, par ex. « docker exec <conteneur> pg_dump -U postgres ». La base « migrée » est celle de DB_DATABASE, déjà migrée par
# `php artisan migrate --database=pgsql_owner`.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
MIGRATED_DB="${DB_DATABASE:-sigls}"
REF_DB="${MIGRATED_DB}_reference"
OUT="$(mktemp -d)"
trap 'rm -rf "$OUT"; dropdb --if-exists "$REF_DB" >/dev/null 2>&1 || true' EXIT

dropdb --if-exists "$REF_DB"
createdb "$REF_DB"
psql -d "$REF_DB" -v ON_ERROR_STOP=1 -q -f "$ROOT/database/schema.sql" >/dev/null

PG_DUMP="${PG_DUMP:-pg_dump}"

dump() {
  $PG_DUMP --schema-only --no-owner --no-privileges --schema=sigls -d "$1" \
    | grep -v -E '^(--|SET |SELECT pg_catalog.set_config|\\restrict|\\unrestrict)' \
    | grep -v 'pg_attver=' \
    | sed '/^$/N;/^\n$/D'
}

dump "$REF_DB" > "$OUT/reference.sql"
dump "$MIGRATED_DB" > "$OUT/migrated.sql"

if ! diff -u "$OUT/reference.sql" "$OUT/migrated.sql" > "$OUT/schema.diff"; then
  echo "ÉCHEC / FAILED : les migrations diffèrent de database/schema.sql" >&2
  head -200 "$OUT/schema.diff" >&2
  exit 1
fi
echo "OK  migrations = database/schema.sql ($(grep -c '^CREATE TABLE' "$OUT/reference.sql") tables)"

psql -d "$MIGRATED_DB" -v ON_ERROR_STOP=1 -q -f "$ROOT/database/tests/smoke_test.sql" 2>&1 | tee "$OUT/smoke.txt" >/dev/null
OK_COUNT="$(grep -c 'NOTICE:  OK' "$OUT/smoke.txt" || true)"
EXPECTED="$(grep -c "RAISE NOTICE 'OK" "$ROOT/database/tests/smoke_test.sql")"
if [ "$OK_COUNT" -ne "$EXPECTED" ]; then
  echo "ÉCHEC / FAILED : tests de fumée $OK_COUNT/$EXPECTED" >&2
  cat "$OUT/smoke.txt" >&2
  exit 1
fi
echo "OK  tests de fumée sur la base migrée : $OK_COUNT/$EXPECTED"
