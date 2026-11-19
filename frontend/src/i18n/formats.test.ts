import { createFormatter } from "next-intl";
import { describe, expect, it } from "vitest";
import { formats } from "./formats";

const at = new Date("2027-01-04T08:30:00Z");
const fmt = (locale: "fr" | "en") => createFormatter({ locale, formats, timeZone: "Africa/Kinshasa" });
const spaces = (s: string) => s.replace(/[  ]/g, " ");

describe("formats régionaux", () => {
  it("formate en français", () => {
    expect(fmt("fr").dateTime(at, "withTime")).toBe("04/01/2027 09:30");
    expect(spaces(fmt("fr").number(1234.5, "quantity"))).toBe("1 234,5");
    expect(spaces(fmt("fr").number(1500, "usd"))).toBe("1 500,00 $US");
  });

  it("formats in English", () => {
    expect(fmt("en").dateTime(at, "withTime")).toMatch(/04\/01\/2027,? 09:30|01\/04\/2027,? 09:30 AM/);
    expect(fmt("en").number(1234.5, "quantity")).toBe("1,234.5");
    expect(fmt("en").number(1500, "usd")).toBe("$1,500.00");
  });
});
