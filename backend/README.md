# SIGLS – API (Laravel)

API REST `/api/v1` de SIGLS. Voir le [README racine](../README.md) pour le
démarrage avec Docker Compose et [docs/](../docs) pour la spécification.

## Commandes utiles

```bash
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate --database=pgsql_owner   # migrations avec le rôle propriétaire
php artisan test                             # tests (base sigls_test)
vendor/bin/pint                              # style
vendor/bin/phpstan analyse                   # analyse statique
php artisan sigls:i18n-check                 # parité des traductions fr/en
```

## Points clés

- **Deux rôles PostgreSQL** : `sigls` (propriétaire, migrations) et `sigls_app`
  (API, non propriétaire, donc soumis à la Row Level Security).
- **Schémas** : tables métier dans `sigls`, tables du framework (cache, files,
  jetons, idempotence) dans `public`. `search_path = public, sigls`.
- **Migrations** : la première charge `database/sql/0001_sigls_baseline.sql`
  (copie figée de `../database/schema.sql`). Toute évolution passe par une
  nouvelle migration **et** la même modification dans `../database/schema.sql` ;
  la CI vérifie que les deux restent identiques (`../scripts/check-schema-parity.sh`).
- **Contexte RLS** : le middleware `SetDatabaseContext` pose `app.user_id`,
  `app.org_ids`, `app.ip` et `app.request_id` à chaque requête. L'en-tête
  `X-Organization-Id` restreint la requête à une organisation autorisée.
- **Erreurs** : format RFC 9457 (`application/problem+json`), titres traduits
  dans `lang/{fr,en}/errors.php`, codes stables.
- **Idempotence** : middleware `idempotent` à poser sur les POST qui créent un
  mouvement, une réservation ou une pièce.
- **Langue** : `Accept-Language` (fr ou en), sinon la langue de l'utilisateur,
  sinon le français. Toute nouvelle clé doit exister dans `lang/fr` et `lang/en`.
