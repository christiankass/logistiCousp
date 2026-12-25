# 10 – Design system de l'interface

L'interface est stylée **exclusivement avec Tailwind CSS 4**. Ni Bootstrap, ni
Materialize CSS, ni feuille de style par module.

## Où se trouve quoi

| Emplacement (`frontend/`) | Contenu |
|---|---|
| `src/app/globals.css` | Import de Tailwind, valeurs du thème (`@theme`), règle d'impression de l'étiquette QR. Rien d'autre. |
| `src/components/ui/` | Composants réutilisables, exportés par `index.ts` |
| `src/components/shell/` | Cadre de l'application : menu latéral, en-tête, compte |
| `src/components/<module>/` | Écrans, assemblés à partir des composants `ui` |

## Couleurs

Thème clair unique, sans mode sombre (choix des utilisateurs). Toujours passer
par ces noms, jamais par un code hexadécimal ou une couleur Tailwind brute.

| Nom | Usage | Exemple |
|---|---|---|
| `canvas` | Fond de page, fond des champs | `bg-canvas` |
| `surface` | Cartes, menu, en-tête | `bg-surface` |
| `ink`, `muted` | Texte principal, texte secondaire | `text-muted` |
| `line` | Bordures et séparateurs | `border-line` |
| `accent`, `accent-strong`, `accent-soft` | Vert SIGLS : actions, survol, fond de sélection | `bg-accent` |
| `success`, `warning`, `danger`, `danger-strong` | États | `text-danger` |

Les cartes et les messages n'ont pas de bordure colorée : l'état se lit dans une
pastille (`Badge`) ou un fond teinté (`Alert`).

## Composants

| Besoin | Composants |
|---|---|
| Actions | `Button`, `ButtonLink` (`variant` : `primary`, `secondary`, `danger` ; `size` : `md`, `sm`), `ButtonGroup` |
| Titres, liens, listes | `PageTitle`, `SectionTitle`, `SubTitle`, `TextLink`, `List` |
| Cartes | `Card`, `CardGrid`, `StatCard` (chiffre clé), `Disclosure` (repliable) |
| Formulaires | `FormGrid`, `FilterBar`, `Field`, `CheckField`, `Input`, `Select`, `Textarea`, `Checkbox`, `Fieldset`, `Legend` |
| Tableaux | `Table`, `Tr`, `Th`, `Td` (`align="right"` pour les nombres) |
| Fiches | `Facts`, `Fact` |
| États et messages | `Badge` (`tone` : `ok`, `warn`, `danger`), `Alert`, `Alerts` |
| Onglets | `Tabs`, `Tab`, `ModuleNav` |

```tsx
<FormGrid card onSubmit={submit}>
  <Field>
    {t("name")}
    <Input required value={name} onChange={(e) => setName(e.target.value)} />
  </Field>
  <ButtonGroup className="col-span-full">
    <Button type="submit">{t("save")}</Button>
    <Button type="button" variant="secondary" onClick={cancel}>{t("cancel")}</Button>
  </ButtonGroup>
</FormGrid>
```

## Règles

1. Un écran n'écrit pas `<button>`, `<input>`, `<table>`, etc. : il prend le composant `ui`.
2. `className` sert à la disposition (`col-span-full`, `grow`), pas à changer l'aspect.
   Un aspect utile deux fois devient une variante du composant.
3. Mobile d'abord, puis `sm:` (640 px), `md:` (768 px), `lg:` (1024 px, menu latéral fixe).
   Seuls les tableaux et les onglets défilent horizontalement, jamais la page.
4. Tout élément interactif garde un contour visible au clavier (`focus-visible`).
5. Vérifier chaque écran en français **et** en anglais, à 390, 820 et 1280 px.
