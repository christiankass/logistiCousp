// Comparaison des catalogues de messages : clés et paramètres ICU ({name}).

/** Aplatis un objet de messages en { "A.b.c": "texte" }. */
export function flatten(obj, prefix = "") {
  const out = {};
  for (const [key, value] of Object.entries(obj)) {
    const path = prefix ? `${prefix}.${key}` : key;
    if (value !== null && typeof value === "object") Object.assign(out, flatten(value, path));
    else out[path] = value;
  }
  return out;
}

// Seuls les noms d'arguments comptent ({name}, {count, plural, …}) : le
// texte des branches ICU ({# ticket}, {aucun …}) diffère d'une langue à l'autre.
function placeholders(text) {
  return [...new Set([...String(text).matchAll(/\{\s*([a-zA-Z0-9_]+)\s*[,}]/g)].map((m) => m[1]))].sort();
}

/** @param {Record<string, object>} catalogs ex. { fr: {...}, en: {...} } */
export function parityProblems(catalogs) {
  const flat = Object.fromEntries(Object.entries(catalogs).map(([l, m]) => [l, flatten(m)]));
  const locales = Object.keys(flat);
  const keys = [...new Set(locales.flatMap((l) => Object.keys(flat[l])))].sort();
  const problems = [];
  for (const key of keys) {
    for (const l of locales) {
      if (!(key in flat[l])) problems.push(`[${l}] clé manquante / missing key: ${key}`);
      else if (typeof flat[l][key] !== "string" || flat[l][key].trim() === "")
        problems.push(`[${l}] valeur vide / empty value: ${key}`);
    }
    const present = locales.filter((l) => typeof flat[l][key] === "string");
    if (present.length === locales.length) {
      const sigs = new Set(present.map((l) => placeholders(flat[l][key]).join(",")));
      if (sigs.size > 1) problems.push(`paramètres différents / placeholder mismatch: ${key}`);
    }
  }
  return problems;
}
