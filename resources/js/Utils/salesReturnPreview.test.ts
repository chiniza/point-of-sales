import { describe, expect, it } from "vitest";
import { salesReturnPreview } from "./salesReturnPreview";

// Espejo de SalesReturnService (servidor): detail.price es el total de
// la línea, no el unitario.
describe("salesReturnPreview", () => {
    it("prorratea el total de línea por cantidad (3 x $100, devolver 3 = $300, no $900)", () => {
        const transaction = {
            payment_status: "paid",
            details: [{ id: 1, qty: 3, price: 300 }],
        };

        const all = salesReturnPreview(transaction, [
            { transaction_detail_id: 1, qty_return: 3 },
        ]);
        expect(all.subtotalByDetail.get(1)).toBe(300);
        expect(all.totalAmount).toBe(300);
        expect(all.settlementAmount).toBe(300);

        const one = salesReturnPreview(transaction, [
            { transaction_detail_id: 1, qty_return: 1 },
        ]);
        expect(one.totalAmount).toBe(100);
    });

    it("reparte descuentos de orden por peso de línea con redondeo acumulado", () => {
        // Líneas 100 + 200, descuento manual 30 => netos 90 y 180.
        const transaction = {
            payment_status: "paid",
            discount: 30,
            details: [
                { id: 1, qty: 1, price: 100 },
                { id: 2, qty: 2, price: 200 },
            ],
        };

        const preview = salesReturnPreview(transaction, [
            { transaction_detail_id: 1, qty_return: 1 },
            { transaction_detail_id: 2, qty_return: 1 },
        ]);
        expect(preview.subtotalByDetail.get(1)).toBe(90);
        expect(preview.subtotalByDetail.get(2)).toBe(90);
        expect(preview.totalAmount).toBe(180);
    });

    it("acumula contra devoluciones previas sin pasarse del neto por redondeo", () => {
        // Neto 100 en 3 piezas: ya devuelta 1 por $33; devolver las 2
        // restantes suma $67 (total exacto 100).
        const transaction = {
            payment_status: "paid",
            details: [
                {
                    id: 1,
                    qty: 3,
                    price: 100,
                    returned_completed_qty: 1,
                    returned_completed_amount: 33,
                },
            ],
        };

        const preview = salesReturnPreview(transaction, [
            { transaction_detail_id: 1, qty_return: 2 },
        ]);
        expect(preview.totalAmount).toBe(67);
    });

    it("resta el reemplazo a sell_price (topado) y puede dar negativo sin reembolso", () => {
        const transaction = {
            payment_status: "paid",
            details: [{ id: 1, qty: 1, price: 100 }],
            exchange_products: [{ id: 9, sell_price: 150 }],
        };

        const preview = salesReturnPreview(transaction, [
            {
                transaction_detail_id: 1,
                qty_return: 1,
                exchange_product_id: 9,
                exchange_qty: 1,
                // Precio cliente arriba del sell_price: el servidor lo topa.
                exchange_unit_price: 999,
            },
        ]);
        expect(preview.totalAmount).toBe(-50);
        expect(preview.settlementAmount).toBe(0);
    });

    it("crédito: baja el receivable y solo reembolsa lo pagado de más", () => {
        const transaction = {
            payment_method: "pay_later",
            payment_status: "unpaid",
            receivable: { total: 300, paid: 100 },
            details: [{ id: 1, qty: 3, price: 300 }],
        };

        const preview = salesReturnPreview(transaction, [
            { transaction_detail_id: 1, qty_return: 3 },
        ]);
        expect(preview.totalAmount).toBe(300);
        expect(preview.receivableAfter).toBe(0);
        expect(preview.settlementAmount).toBe(100);
    });
});
