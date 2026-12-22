/**
 * Formato de ticket térmico por sucursal/caja (espejo de
 * App\Services\TicketFormatService). buildTicketLines genera las
 * líneas exactas que salen por ESC/POS; la vista previa del editor
 * renderiza esas mismas líneas, así lo que se ve es lo que se imprime.
 */

export interface TicketFormat {
    paper_size: "58mm" | "80mm";
    /** 0 = automático según papel (58mm: 32, 80mm: 48). */
    chars_per_line: number;
    show_logo: boolean;
    header_text: string;
    footer_text: string;
    show_customer: boolean;
    show_seller: boolean;
    show_branch: boolean;
    show_tax: boolean;
    show_shipping: boolean;
    show_delivery: boolean;
    show_rental: boolean;
    auto_cut: boolean;
    open_drawer: "cash" | "always" | "never";
}

export interface TicketFormats {
    default: TicketFormat;
    cajas: Record<string, TicketFormat>;
}

export const DEFAULT_TICKET_FORMAT: TicketFormat = {
    paper_size: "80mm",
    chars_per_line: 0,
    show_logo: true,
    header_text: "",
    footer_text: "",
    show_customer: true,
    show_seller: true,
    show_branch: true,
    show_tax: true,
    show_shipping: true,
    show_delivery: true,
    show_rental: true,
    auto_cut: true,
    open_drawer: "cash",
};

export function normalizeTicketFormat(
    format?: Partial<TicketFormat> | null
): TicketFormat {
    const merged = { ...DEFAULT_TICKET_FORMAT, ...(format || {}) };
    merged.paper_size = merged.paper_size === "58mm" ? "58mm" : "80mm";
    const chars = Number(merged.chars_per_line) || 0;
    merged.chars_per_line =
        chars === 0 ? 0 : Math.max(24, Math.min(64, Math.trunc(chars)));
    if (!["cash", "always", "never"].includes(merged.open_drawer)) {
        merged.open_drawer = "cash";
    }
    merged.header_text = String(merged.header_text || "");
    merged.footer_text = String(merged.footer_text || "");
    return merged;
}

export function charsPerLine(format: TicketFormat): number {
    if (format.chars_per_line > 0) return format.chars_per_line;
    return format.paper_size === "58mm" ? 32 : 48;
}

/** Perfil efectivo: el de la caja si existe, si no el de la sucursal. */
export function resolveTicketFormat(
    formats?: TicketFormats | Partial<TicketFormat> | null,
    caja?: string | null
): TicketFormat {
    if (!formats) return normalizeTicketFormat();
    if ("default" in formats || "cajas" in formats) {
        const all = formats as TicketFormats;
        const name = (caja || "").trim();
        if (name && all.cajas?.[name]) {
            return normalizeTicketFormat(all.cajas[name]);
        }
        return normalizeTicketFormat(all.default);
    }
    return normalizeTicketFormat(formats as Partial<TicketFormat>);
}

/**
 * La caja es esta computadora: su nombre vive en localStorage y elige
 * el perfil de formato de la sucursal. Vacío = predeterminado.
 */
const CAJA_KEY = "ticket_caja";

export function getLocalCaja(): string {
    try {
        return localStorage.getItem(CAJA_KEY) || "";
    } catch {
        return "";
    }
}

export function setLocalCaja(caja: string): void {
    try {
        if (caja.trim()) localStorage.setItem(CAJA_KEY, caja.trim());
        else localStorage.removeItem(CAJA_KEY);
    } catch {
        // sin localStorage (SSR/privado): queda el predeterminado
    }
}

export interface TicketLine {
    text: string;
    bold?: boolean;
}

export interface TicketData {
    store_name?: string;
    store_address?: string;
    store_phone?: string;
    branch_name?: string | null;
    logo_url?: string | null;
    header_text?: string;
    footer_text?: string;
    title?: string;
    invoice?: string;
    created_at?: string;
    cashier?: string | null;
    seller_name?: string | null;
    customer_name?: string | null;
    order_type_label?: string | null;
    items?: { qty: number; name: string; price: number }[];
    money: (v: number) => string;
    subtotal?: number;
    discount_total?: number;
    tax_total?: number;
    shipping_cost?: number;
    grand_total?: number;
    total_label?: string;
    payment_method_label?: string | null;
    cash_received?: number | null;
    change?: number;
    is_cash?: boolean;
    delivery?: {
        type_label?: string;
        recipient_name?: string | null;
        recipient_phone?: string | null;
        street?: string | null;
        colonia?: string | null;
        municipio?: string | null;
        estado?: string | null;
        cp?: string | null;
        carrier?: string | null;
        tracking?: string | null;
        shipping_cost?: number;
        included?: boolean;
    } | null;
    /** Bloque de renta (ticket de renta / venta con renta). */
    rental?: { label: string; amount?: number | null }[] | null;
    note?: string | null;
    footer?: string;
    labels?: Partial<Record<string, string>>;
}

const FALLBACK_LABELS: Record<string, string> = {
    branch: "Sucursal",
    seller: "Vendedor",
    customer: "Cliente",
    type: "Tipo",
    subtotal: "Subtotal",
    discount: "Descuento",
    tax: "IVA incluido",
    shipping: "Envío",
    total: "TOTAL",
    pay: "Pago",
    cash: "Efectivo",
    change: "Cambio",
    deliveryData: "Entrega",
    tracking: "Guía",
    shippingCost: "Costo de envío",
    includedInTotal: "incluido en total",
    notIncludedInTotal: "no incluido en total",
    note: "Nota",
    thankYou: "¡Gracias por su compra!",
};

function wrap(text: string, width: number): string[] {
    const words = String(text).split(/\s+/).filter(Boolean);
    if (words.length === 0) return [""];
    const lines: string[] = [];
    let current = "";
    for (const word of words) {
        const chunks =
            word.length > width
                ? word.match(new RegExp(`.{1,${width}}`, "g")) || [word]
                : [word];
        for (const chunk of chunks) {
            if (!current) current = chunk;
            else if (current.length + 1 + chunk.length <= width) {
                current += ` ${chunk}`;
            } else {
                lines.push(current);
                current = chunk;
            }
        }
    }
    if (current) lines.push(current);
    return lines;
}

/** Líneas exactas del ticket según formato (vista previa = impresión). */
export function buildTicketLines(
    data: TicketData,
    formatInput?: Partial<TicketFormat> | null
): TicketLine[] {
    const format = normalizeTicketFormat(formatInput);
    const width = charsPerLine(format);
    const label = (key: string) =>
        data.labels?.[key] || FALLBACK_LABELS[key] || key;
    const lines: TicketLine[] = [];
    const center = (text: string, bold = false) => {
        for (const part of wrap(text, width)) {
            const pad = Math.max(0, Math.floor((width - part.length) / 2));
            lines.push({ text: " ".repeat(pad) + part, bold });
        }
    };
    const left = (text: string, bold = false) => {
        for (const part of wrap(text, width)) lines.push({ text: part, bold });
    };
    const leftRight = (l: string, r: string, bold = false) => {
        const right = String(r);
        const leftText =
            l.length + 1 + right.length > width
                ? l.slice(0, Math.max(1, width - right.length - 1))
                : l;
        const space = Math.max(1, width - leftText.length - right.length);
        lines.push({ text: leftText + " ".repeat(space) + right, bold });
    };
    const separator = () => lines.push({ text: "-".repeat(width) });
    const multiline = (text?: string | null) => {
        for (const part of String(text || "").split("\n")) {
            if (part.trim()) center(part.trim());
        }
    };

    center(data.store_name || "Tienda", true);
    if (format.show_branch && data.branch_name) {
        center(`${label("branch")}: ${data.branch_name}`);
    }
    multiline(data.header_text);
    if (data.store_address) center(data.store_address);
    if (data.store_phone) center(`Tel: ${data.store_phone}`);
    separator();
    if (data.title) center(data.title, true);
    if (data.invoice) leftRight(`#${data.invoice}`, data.created_at || "");
    const seller = data.seller_name || data.cashier;
    if (format.show_seller && seller) leftRight(label("seller"), seller);
    if (format.show_customer && data.customer_name) {
        leftRight(label("customer"), data.customer_name);
    }
    if (data.order_type_label) {
        leftRight(label("type"), data.order_type_label);
    }
    separator();

    for (const item of data.items || []) {
        left(`${item.qty}x ${item.name}`);
        leftRight("", data.money(item.price));
    }

    if (format.show_rental && data.rental?.length) {
        separator();
        for (const row of data.rental) {
            if (row.amount == null) left(row.label);
            else leftRight(row.label, data.money(row.amount));
        }
    }

    separator();
    if (data.subtotal != null) {
        leftRight(label("subtotal"), data.money(data.subtotal));
    }
    if ((data.discount_total || 0) > 0) {
        leftRight(label("discount"), `-${data.money(data.discount_total!)}`);
    }
    if (format.show_tax && (data.tax_total || 0) > 0) {
        leftRight(label("tax"), data.money(data.tax_total!));
    }
    if (format.show_shipping && (data.shipping_cost || 0) > 0) {
        leftRight(label("shipping"), data.money(data.shipping_cost!));
    }
    if (data.grand_total != null) {
        leftRight(
            data.total_label || label("total"),
            data.money(data.grand_total),
            true
        );
    }
    separator();
    if (data.payment_method_label) {
        leftRight(label("pay"), data.payment_method_label);
    }
    if (data.cash_received != null) {
        leftRight(label("cash"), data.money(data.cash_received));
    }
    if ((data.change || 0) > 0) {
        leftRight(label("change"), data.money(data.change!));
    }

    if (format.show_delivery && data.delivery) {
        separator();
        left(
            `${label("deliveryData")}: ${data.delivery.type_label || ""}`.trim()
        );
        const address = [
            data.delivery.colonia,
            data.delivery.municipio,
            data.delivery.estado,
            data.delivery.cp,
        ]
            .filter(Boolean)
            .join(", ");
        for (const part of [
            data.delivery.recipient_name,
            data.delivery.recipient_phone,
            data.delivery.street,
            address,
            data.delivery.carrier,
            data.delivery.tracking
                ? `${label("tracking")}: ${data.delivery.tracking}`
                : null,
        ]) {
            if (part) left(String(part));
        }
        if (format.show_shipping && (data.delivery.shipping_cost || 0) > 0) {
            leftRight(
                label("shippingCost"),
                `${data.money(data.delivery.shipping_cost!)} (${
                    data.delivery.included
                        ? label("includedInTotal")
                        : label("notIncludedInTotal")
                })`
            );
        }
    }

    if (data.note) left(`${label("note")}: ${data.note}`);
    separator();
    multiline(data.footer_text);
    center(data.footer || label("thankYou"));

    return lines;
}

/** ¿Debe abrirse el cajón con este formato y esta venta? */
export function shouldOpenDrawer(
    formatInput: Partial<TicketFormat> | null | undefined,
    isCash: boolean
): boolean {
    const format = normalizeTicketFormat(formatInput);
    return (
        format.open_drawer === "always" ||
        (format.open_drawer === "cash" && isCash)
    );
}
