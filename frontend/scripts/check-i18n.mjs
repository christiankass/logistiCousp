// Échoue si une clé manque en français ou en anglais (US-006). Lancé en CI.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { flatten, parityProblems } from "./i18n-parity.mjs";

const dir = join(dirname(fileURLToPath(import.meta.url)), "..", "messages");
const catalogs = Object.fromEntries(
  ["fr", "en"].map((l) => [l, JSON.parse(readFileSync(join(dir, `${l}.json`), "utf8"))]),
);

const problems = parityProblems(catalogs);
if (problems.length) {
  for (const p of problems) console.error(p);
  process.exit(1);
}
console.log(`OK  ${Object.keys(flatten(catalogs.fr)).length} clés en français et en anglais / keys in French and English`);
