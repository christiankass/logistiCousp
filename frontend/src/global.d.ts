import type { formats } from "./i18n/formats";
import type { routing } from "./i18n/routing";
import type messages from "../messages/fr.json";

// Les clés de traduction sont typées à partir du français : une clé absente
// fait échouer `tsc`. scripts/check-i18n.mjs vérifie que l'anglais a les mêmes.
declare module "next-intl" {
  interface AppConfig {
    Locale: (typeof routing.locales)[number];
    Messages: typeof messages;
    Formats: typeof formats;
  }
}
