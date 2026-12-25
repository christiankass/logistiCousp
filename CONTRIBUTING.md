# Contribuer à SIGLS

## Règles permanentes

1. **Bilingue, toujours.** Chaque libellé, message d'erreur, e-mail, PDF et export
   existe en français **et** en anglais. La CI échoue si une clé manque dans une
   des deux langues (`php artisan sigls:i18n-check`, `npm run i18n:check`).
2. **Le schéma de référence fait foi.** Toute évolution de la base passe par une
   migration Laravel **et** la même modification dans `database/schema.sql`.
   La CI compare les deux (`scripts/check-schema-parity.sh`).
3. **Aucun secret dans le dépôt** (ENF-S6) : les `.env` sont ignorés, seuls les
   `.env.example` sont versionnés.

## Branches et pull requests

- Une branche par sujet, une pull request vers `main`.
- La CI (`.github/workflows/ci.yml`) lance : tests du schéma SQL, Pint, PHPStan,
  parité des traductions, parité migrations/schéma, PHPUnit, ESLint, TypeScript,
  Vitest, build Next.js et `docker compose up` avec contrôle de `/health`.
- **Une PR rouge ne doit pas pouvoir être fusionnée** (US-002) : dans GitHub,
  *Settings → Branches → Add branch protection rule* (ou *Rules → Rulesets*)
  pour `main`, cocher *Require status checks to pass* et sélectionner les jobs
  `Schéma SQL`, `Backend (Laravel)`, `PWA (Next.js)` et `Docker Compose (US-001)`.

## Conventions

- Messages de commit : `type(portée): résumé` (`feat`, `fix`, `docs`, `chore`, `test`).
- Backend : un module par dossier `backend/app/Modules/<Module>` ; erreurs métier
  levées avec `ApiProblem` et un code stable de `docs/06-api.md`.
- PWA : textes uniquement via `next-intl` (`messages/fr.json`, `messages/en.json`) ;
  aucune chaîne en dur dans les composants.
- Styles : **Tailwind CSS uniquement** (ni Bootstrap, ni Materialize, ni nouvelle feuille CSS),
  avec les composants de `frontend/src/components/ui` ; voir `docs/10-design-system.md`.
