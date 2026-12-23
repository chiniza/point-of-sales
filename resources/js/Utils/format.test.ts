import { afterAll, beforeAll, describe, expect, it } from "vitest";
import i18n from "@/i18n";
import {
    formatCurrency,
    formatDate,
    formatDateTime,
    formatNumber,
    formatPercentage,
    formatTime,
    storeToday,
} from "./format";

// TMHC/MX: MXN en es-MX, pesos enteros sin decimales (montos int en BD).
describe("format utilities (es-MX)", () => {
    beforeAll(async () => {
        await i18n.changeLanguage("es");
    });

    it("formats currency as Mexican pesos without decimals", () => {
        expect(formatCurrency(150000)).toContain("$150,000");
        expect(formatCurrency(599)).toBe("$599");
        expect(formatCurrency(null)).toContain("0");
    });

    it("formats numbers with Mexican separators", () => {
        expect(formatNumber(1234567)).toBe("1,234,567");
        expect(formatNumber(12.345, { maximumFractionDigits: 2 })).toBe(
            "12.35"
        );
        expect(formatPercentage(12.5)).toBe("12.5");
    });

    it("formats dates and returns a dash for empty values", () => {
        expect(formatDate("2026-11-29")).toContain("29");
        expect(formatDate("2026-11-29")).toContain("2026");
        expect(formatDate(null)).toBe("-");
        expect(formatDate("not-a-date")).toBe("-");
    });

    it("formats date time and time", () => {
        expect(formatDateTime("2026-11-29T14:30:00")).toContain("2026");
        expect(formatTime("2026-11-29T14:30:00")).toMatch(/2:30/); // es-MX: 12 h
    });

    it("uses America/Monterrey store time regardless of device zone", () => {
        // 2026-11-29T02:30Z = 2026-11-28 20:30 en Monterrey.
        expect(formatDate("2026-11-29T02:30:00Z")).toContain("28");
        expect(formatTime("2026-11-29T02:30:00Z")).toMatch(/8:30/);
        // Fecha sola no se corre al día anterior; naive = hora tienda.
        expect(formatDate("2026-11-29")).toContain("29");
        expect(formatTime("2026-11-29T14:30:00")).toMatch(/2:30/);
        // Noche en Monterrey: en UTC ya es el día siguiente.
        expect(storeToday(new Date("2026-11-29T02:30:00Z"))).toBe("2026-11-28");
        expect(storeToday(new Date("2026-11-29T18:00:00Z"))).toBe("2026-11-29");
    });

    it("supports dateStyle without conflicting date components", () => {
        expect(formatDate("2026-11-29", { dateStyle: "medium" })).toContain(
            "2026"
        );
        expect(
            formatDateTime("2026-11-29T14:30:00", {
                dateStyle: "medium",
                timeStyle: "short",
            })
        ).toContain("2026");
    });

    it("supports explicit components without conflicting style options", () => {
        expect(
            formatDateTime("2026-11-29T14:30:00", {
                year: "numeric",
                month: "long",
                day: "numeric",
            })
        ).toContain("2026");
        expect(formatTime("2026-11-29T14:30:00", { hour: "2-digit" })).toMatch(
            /02|2/
        );
    });
});

describe("format utilities (en)", () => {
    beforeAll(async () => {
        await i18n.changeLanguage("en");
    });

    afterAll(async () => {
        await i18n.changeLanguage("es");
    });

    it("keeps the peso symbol with English grouping", () => {
        expect(formatCurrency(150000)).toContain("$");
        expect(formatCurrency(150000)).toContain("150,000");
    });

    it("formats numbers with English separators", () => {
        expect(formatNumber(1234567)).toBe("1,234,567");
        expect(formatNumber(12.345, { maximumFractionDigits: 2 })).toBe(
            "12.35"
        );
        expect(formatPercentage(12.5)).toBe("12.5");
    });

    it("formats dates with English month names and 24-hour time", () => {
        expect(formatDate("2026-11-29")).toBe("29 Nov 2026");
        expect(formatDateTime("2026-11-29T14:30:00")).toContain("Sunday");
        expect(formatDateTime("2026-11-29T14:30:00")).toContain("14:30");
        expect(formatTime("2026-11-29T14:30:00")).toBe("14:30");
    });
});
