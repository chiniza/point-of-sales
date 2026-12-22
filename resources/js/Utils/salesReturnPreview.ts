/**
 * Preview de devolución con la MISMA fórmula del servidor
 * (App\Services\SalesReturnService::prepareDraftPayload):
 *
 * - detail.price es el TOTAL de la línea vendida (ya con promo), no el
 *   precio unitario: se prorratea por cantidad, nunca qty × price.
 * - Los descuentos de orden (manual + lealtad + cupón) se reparten por
 *   peso de línea con redondeo acumulado; el envío no se reembolsa.
 * - El subtotal de cada renglón es acumulado contra lo ya devuelto
 *   (qty y monto de devoluciones completadas previas), para que devolver
 *   en partes sume exactamente el neto de la línea.
 * - total = Σ subtotales − Σ (exchange_qty × exchange_unit_price), con
 *   exchange_unit_price topado al sell_price vigente del reemplazo
 *   (sin precio capturado, el sell_price). Puede ser negativo si el
 *   reemplazo es más caro.
 * - Settlement: crédito (pay_later) baja el receivable y solo reembolsa
 *   lo ya pagado de más; venta pagada reembolsa max(0, total).
 */

export interface SalesReturnPreviewDetail {
    id: number;
    qty: number;
    /** Total de la línea vendida. */
    price: number;
    returned_completed_qty?: number;
    returned_completed_amount?: number;
}

export interface SalesReturnPreviewItem {
    transaction_detail_id: number;
    qty_return: number;
    exchange_product_id?: number | null;
    exchange_qty?: number;
    exchange_unit_price?: number | null;
}

export interface SalesReturnPreviewTransaction {
    discount?: number;
    loyalty_discount_total?: number;
    customer_voucher_discount?: number;
    payment_method?: string;
    payment_status?: string;
    receivable?: { total: number; paid: number } | null;
    details: SalesReturnPreviewDetail[];
    exchange_products?: { id: number; sell_price: number }[];
}

/** Neto pagado por línea: total menos su parte de descuentos de orden. */
export function salesReturnLineNets(
    transaction: SalesReturnPreviewTransaction
): Map<number, number> {
    const details = [...transaction.details].sort((a, b) => a.id - b.id);
    const linesTotal = details.reduce(
        (carry, detail) => carry + Math.max(0, Number(detail.price || 0)),
        0
    );
    const orderDiscount = Math.min(
        Math.max(0, Number(transaction.discount || 0)) +
            Math.max(0, Number(transaction.loyalty_discount_total || 0)) +
            Math.max(0, Number(transaction.customer_voucher_discount || 0)),
        linesTotal
    );

    const nets = new Map<number, number>();
    let cumulativeLine = 0;
    let cumulativeAllocated = 0;

    for (const detail of details) {
        const line = Math.max(0, Number(detail.price || 0));
        cumulativeLine += line;
        const allocatedTarget =
            linesTotal > 0
                ? Math.round((orderDiscount * cumulativeLine) / linesTotal)
                : 0;
        const allocated = allocatedTarget - cumulativeAllocated;
        cumulativeAllocated = allocatedTarget;
        nets.set(detail.id, Math.max(0, line - allocated));
    }

    return nets;
}

export function salesReturnPreview(
    transaction: SalesReturnPreviewTransaction,
    items: SalesReturnPreviewItem[]
) {
    const lineNets = salesReturnLineNets(transaction);
    const detailById = new Map(
        transaction.details.map((detail) => [detail.id, detail])
    );

    // Renglones duplicados del mismo detalle se acumulan, igual que el
    // servidor, antes de prorratear.
    const merged = new Map<number, SalesReturnPreviewItem>();
    for (const item of items) {
        const qtyReturn = Number(item.qty_return || 0);
        if (qtyReturn < 1) continue;
        const existing = merged.get(item.transaction_detail_id);
        if (!existing) {
            merged.set(item.transaction_detail_id, {
                ...item,
                qty_return: qtyReturn,
                exchange_qty: Number(item.exchange_qty || 0),
            });
            continue;
        }
        existing.qty_return += qtyReturn;
        existing.exchange_qty =
            Number(existing.exchange_qty || 0) + Number(item.exchange_qty || 0);
        if (!existing.exchange_product_id && item.exchange_product_id) {
            existing.exchange_product_id = item.exchange_product_id;
            existing.exchange_unit_price = item.exchange_unit_price ?? null;
        }
    }

    const subtotalByDetail = new Map<number, number>();
    let totalAmount = 0;

    for (const item of merged.values()) {
        const detail = detailById.get(item.transaction_detail_id);
        if (!detail) continue;

        const qtySold = Number(detail.qty || 0);
        const qtyReturnedBefore = Number(detail.returned_completed_qty || 0);
        const alreadyRefunded = Number(detail.returned_completed_amount || 0);
        const lineNet = lineNets.get(detail.id) ?? 0;

        let subtotal = 0;
        if (qtySold >= 1) {
            const cumulativeTarget = Math.round(
                (lineNet * (qtyReturnedBefore + item.qty_return)) / qtySold
            );
            subtotal = Math.max(
                0,
                Math.min(
                    cumulativeTarget - alreadyRefunded,
                    lineNet - alreadyRefunded
                )
            );
        }
        subtotalByDetail.set(detail.id, subtotal);
        totalAmount += subtotal;

        const exchangeQty = Number(item.exchange_qty || 0);
        if (item.exchange_product_id && exchangeQty > 0) {
            const product = (transaction.exchange_products || []).find(
                (candidate) => candidate.id === item.exchange_product_id
            );
            const serverPrice = Math.max(0, Number(product?.sell_price || 0));
            const exchangeUnitPrice =
                item.exchange_unit_price == null
                    ? serverPrice
                    : Math.max(
                          0,
                          Math.min(Number(item.exchange_unit_price), serverPrice)
                      );
            totalAmount -= exchangeQty * exchangeUnitPrice;
        }
    }

    let receivableAfter: number | null = null;
    let settlementAmount = 0;

    if (transaction.payment_method === "pay_later" && transaction.receivable) {
        receivableAfter = Math.max(
            0,
            Number(transaction.receivable.total || 0) - totalAmount
        );
        settlementAmount = Math.max(
            0,
            Number(transaction.receivable.paid || 0) - receivableAfter
        );
    } else if (transaction.payment_status === "paid") {
        settlementAmount = Math.max(0, totalAmount);
    }

    return { subtotalByDetail, totalAmount, receivableAfter, settlementAmount };
}
