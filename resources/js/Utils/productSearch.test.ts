import { describe, expect, it } from "vitest";
import { findProductByCode, matchesProductSearch } from "./productSearch";

const product = {
    title: "Silla de Ruedas Económica",
    barcode: "7501234567890",
    sku: "TMHC-SIL-001",
};

describe("matchesProductSearch (parcial)", () => {
    it("encuentra por nombre parcial sin importar mayúsculas", () => {
        expect(matchesProductSearch(product, "silla de")).toBe(true);
        expect(matchesProductSearch(product, "RUEDAS")).toBe(true);
    });

    it("encuentra por EAN parcial y exacto", () => {
        expect(matchesProductSearch(product, "750123")).toBe(true);
        expect(matchesProductSearch(product, "7501234567890")).toBe(true);
    });

    it("encuentra por SKU parcial y exacto sin importar mayúsculas", () => {
        expect(matchesProductSearch(product, "sil-00")).toBe(true);
        expect(matchesProductSearch(product, "tmhc-sil-001")).toBe(true);
    });

    it("ignora espacios extremos y la búsqueda vacía coincide con todo", () => {
        expect(matchesProductSearch(product, "  sil  ")).toBe(true);
        expect(matchesProductSearch(product, "")).toBe(true);
        expect(matchesProductSearch(product, "   ")).toBe(true);
    });

    it("no coincide con un término ajeno ni con campos nulos", () => {
        expect(matchesProductSearch(product, "andadera")).toBe(false);
        expect(
            matchesProductSearch({ title: "Gasas", barcode: null, sku: null }, "750")
        ).toBe(false);
    });
});

describe("findProductByCode (exacto, Enter del escáner)", () => {
    const other = { title: "Andadera", barcode: "7509999999999", sku: "TMHC-AND-002" };
    const products = [product, other];

    it("encuentra por EAN exacto", () => {
        expect(findProductByCode(products, "7501234567890")).toBe(product);
    });

    it("encuentra por SKU exacto sin importar mayúsculas ni espacios", () => {
        expect(findProductByCode(products, " tmhc-and-002 ")).toBe(other);
    });

    it("no agrega con código parcial", () => {
        expect(findProductByCode(products, "750123")).toBeUndefined();
        expect(findProductByCode(products, "TMHC-SIL")).toBeUndefined();
        expect(findProductByCode(products, "")).toBeUndefined();
    });

    it("el EAN gana si el código es SKU de otro producto", () => {
        const clash = { title: "Otro", barcode: "111", sku: "7501234567890" };
        expect(findProductByCode([clash, product], "7501234567890")).toBe(product);
    });
});
