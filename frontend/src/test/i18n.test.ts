import { describe, expect, it } from "vitest";
import en from "../../messages/en.json";
import fr from "../../messages/fr.json";
import { parityProblems } from "../../scripts/i18n-parity.mjs";

describe("traductions / translations", () => {
  it("ont les mêmes clés et paramètres en français et en anglais", () => {
    expect(parityProblems({ fr, en })).toEqual([]);
  });

  it("signalent une clé manquante et un paramètre différent", () => {
    const problems = parityProblems({
      fr: { A: { hello: "Bonjour {name}", only: "Seulement en français" } },
      en: { A: { hello: "Hello {user}" } },
    });
    expect(problems).toContain("[en] clé manquante / missing key: A.only");
    expect(problems).toContain("paramètres différents / placeholder mismatch: A.hello");
  });
});
