import { describe, expect, it } from "vitest";
import {
    buildTicketLines,
    charsPerLine,
    normalizeTicketFormat,
    resolveTicketFormat,
    shouldOpenDrawer,
    type TicketData,
} from "./ticketFormat";
import { buildReceiptBytes, rasterBytesFromPixels } from "./escpos";

const data: TicketData = {
    store_name: "Tienda Médica Health Care",
    branch_name: "Vista Hermosa",
    header_text: "Equipo médico a domicilio",
    footer_text: "WhatsApp 81 1159 6528",
    invoice: "VH-000123",
    created_at: "22/12/2026",
    seller_name: "Michell",
    customer_name: "María González",
    items: [{ qty: 1, name: "Silla de ruedas económica", price: 1849 }],
    money: (v) => `$${v.toLocaleString("es-MX")}`,
    subtotal: 1594,
    tax_total: 255,
    shipping_cost: 99,
    grand_total: 1948,
    payment_method_label: "Efectivo",
    cash_received: 2000,
    change: 52,
    is_cash: true,
    delivery: {
        type_label: "Local",
        recipient_name: "María González",
        street: "Canadá 206",
        shipping_cost: 99,
        included: true,
    },
    rental: [{ label: "Depósito en garantía", amount: 1000 }],
};

describe("ticketFormat", () => {
    it("resuelve el perfil de la caja y cae al de la sucursal", () => {
        const formats = {
            default: normalizeTicketFormat({ paper_size: "80mm" }),
            cajas: { "Caja 1": normalizeTicketFormat({ paper_size: "58mm" }) },
        };
        expect(resolveTicketFormat(formats, "Caja 1").paper_size).toBe("58mm");
        expect(resolveTicketFormat(formats, "Caja 9").paper_size).toBe("80mm");
        expect(resolveTicketFormat(formats, "").paper_size).toBe("80mm");
        expect(resolveTicketFormat(null).paper_size).toBe("80mm");
    });

    it("ancho automático 32/48 y manual acotado", () => {
        expect(charsPerLine(normalizeTicketFormat({ paper_size: "58mm" }))).toBe(32);
        expect(charsPerLine(normalizeTicketFormat({ paper_size: "80mm" }))).toBe(48);
        expect(
            charsPerLine(normalizeTicketFormat({ chars_per_line: 40 }))
        ).toBe(40);
        expect(
            normalizeTicketFormat({ chars_per_line: 200 }).chars_per_line
        ).toBe(64);
    });

    it("58mm: ninguna línea pasa de 32 caracteres y respeta campos", () => {
        const lines = buildTicketLines(data, {
            paper_size: "58mm",
            show_customer: false,
            show_tax: false,
            show_delivery: false,
        });
        for (const line of lines) {
            expect(line.text.length).toBeLessThanOrEqual(32);
        }
        const text = lines.map((l) => l.text).join("\n");
        expect(text).toContain("Sucursal: Vista Hermosa");
        expect(text).toContain("Equipo médico a domicilio");
        expect(text).toContain("WhatsApp 81 1159 6528");
        expect(text).toContain("Depósito en garantía");
        expect(text).not.toContain("Cliente");
        expect(text).not.toContain("IVA incluido");
        expect(text).not.toContain("Canadá 206");
    });

    it("80mm muestra cliente, IVA, envío, delivery y renta", () => {
        const text = buildTicketLines(data, { paper_size: "80mm" })
            .map((l) => l.text)
            .join("\n");
        expect(text).toContain("María González");
        expect(text).toContain("IVA incluido");
        expect(text).toContain("Canadá 206");
        expect(text).toContain("Depósito en garantía");
        for (const line of text.split("\n")) {
            expect(line.length).toBeLessThanOrEqual(48);
        }
    });

    it("cajón según formato y forma de pago", () => {
        expect(shouldOpenDrawer({ open_drawer: "cash" }, true)).toBe(true);
        expect(shouldOpenDrawer({ open_drawer: "cash" }, false)).toBe(false);
        expect(shouldOpenDrawer({ open_drawer: "always" }, false)).toBe(true);
        expect(shouldOpenDrawer({ open_drawer: "never" }, true)).toBe(false);
    });
});

describe("escpos con formato", () => {
    it("corta y abre cajón solo si el formato lo pide", () => {
        const withCut = buildReceiptBytes(data, "80mm", {
            paper_size: "80mm",
            auto_cut: true,
            open_drawer: "cash",
        });
        expect(Array.from(withCut.slice(-4))).toEqual([0x1d, 0x56, 0x42, 0x00]);
        expect(
            Array.from(withCut).join(",")
        ).toContain([0x1b, 0x70, 0x00].join(","));

        const noCut = buildReceiptBytes(data, "58mm", {
            paper_size: "58mm",
            auto_cut: false,
            open_drawer: "never",
        });
        expect(Array.from(noCut.slice(-4))).not.toEqual([0x1d, 0x56, 0x42, 0x00]);
        expect(Array.from(noCut).join(",")).not.toContain(
            [0x1b, 0x70, 0x00].join(",")
        );
    });

    it("raster de logo GS v 0 con umbral", () => {
        const bytes = rasterBytesFromPixels(
            new Uint8Array([0, 255, 0, 255, 0, 255, 0, 255]),
            8,
            1
        );
        expect(Array.from(bytes.slice(0, 8))).toEqual([
            0x1d, 0x76, 0x30, 0x00, 1, 0, 1, 0,
        ]);
        expect(bytes[8]).toBe(0b10101010);
    });
});
