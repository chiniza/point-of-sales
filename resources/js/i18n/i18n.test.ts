import { afterAll, beforeAll, describe, expect, it } from "vitest";
import i18n from "@/i18n";
import es from "./locales/es.json";
import en from "./locales/en.json";
import landingEs from "./locales/landing-es.json";
import landingEn from "./locales/landing-en.json";

function flatKeys(obj: Record<string, unknown>, prefix = ""): string[] {
    return Object.entries(obj).flatMap(([key, value]) => {
        const path = prefix ? `${prefix}.${key}` : key;
        return value && typeof value === "object"
            ? flatKeys(value as Record<string, unknown>, path)
            : [path];
    });
}

describe("translation pluralization", () => {
    beforeAll(async () => {
        await i18n.changeLanguage("en");
    });

    afterAll(async () => {
        await i18n.changeLanguage("es");
    });

    it("uses English singular and plural forms", () => {
        expect(i18n.t("transactions.itemCount", { count: 1 })).toBe("1 item");
        expect(i18n.t("transactions.itemCount", { count: 2 })).toBe("2 items");
        expect(i18n.t("reports.insights.newCustomers", { count: 1 })).toBe(
            "1 new customer"
        );
        expect(i18n.t("receipt.tenderCount", { count: 3 })).toBe("3 tenders");
    });

    it("uses Spanish singular and plural forms", async () => {
        await i18n.changeLanguage("es");
        expect(i18n.t("transactions.itemCount", { count: 1 })).toBe(
            "1 artículo"
        );
        expect(i18n.t("transactions.itemCount", { count: 2 })).toBe(
            "2 artículos"
        );
        await i18n.changeLanguage("en");
    });
});

describe("locale key parity (es/en only)", () => {
    it("app locales expose exactly the same keys", () => {
        expect(flatKeys(en).sort()).toEqual(flatKeys(es).sort());
    });

    it("landing locales expose exactly the same keys", () => {
        expect(flatKeys(landingEn).sort()).toEqual(flatKeys(landingEs).sort());
    });

    it("resolves previously missing visible keys in both languages", async () => {
        await i18n.changeLanguage("es");
        expect(i18n.t("stockMutations.allProducts")).toBe("Todos los productos");
        await i18n.changeLanguage("en");
        expect(i18n.t("stockMutations.allProducts")).toBe("All products");
        expect(i18n.t("quotations.title")).toBe("Quotations");
    });
});
