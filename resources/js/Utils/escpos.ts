import i18n from "@/i18n";
import axios from "axios";
import {
    buildTicketLines,
    normalizeTicketFormat,
    shouldOpenDrawer,
    type TicketData,
    type TicketFormat,
} from "@/Utils/ticketFormat";
// ponytail: raw ESC/POS byte generator — no heavy lib, 58mm/80mm + cutter + drawer kick
// El contenido sale de buildTicketLines (ticketFormat.ts): la vista previa
// del editor y el papel muestran exactamente las mismas líneas.

const ESC = 0x1b;
const GS = 0x1d;

function textBytes(text) {
    return Array.from(new TextEncoder().encode(text));
}

function receiptLabels() {
    return {
        seller: i18n.t("common.labels.cashier"),
        customer: i18n.t("customers.title"),
        type: i18n.t("common.labels.type"),
        subtotal: i18n.t("common.labels.subtotal"),
        discount: i18n.t("common.labels.discount"),
        tax: i18n.t("transactions.taxLabel"),
        shipping: i18n.t("transactions.shipping"),
        total: i18n.t("receipt.total"),
        pay: i18n.t("receipt.pay"),
        cash: i18n.t("transactions.paymentMethods.cash"),
        change: i18n.t("receipt.change"),
        deliveryData: i18n.t("receipt.deliveryData"),
        tracking: i18n.t("receipt.tracking"),
        shippingCost: i18n.t("receipt.shippingCost"),
        includedInTotal: i18n.t("receipt.includedInTotal"),
        notIncludedInTotal: i18n.t("receipt.notIncludedInTotal"),
    };
}

function buildReceiptBytes(
    data: TicketData,
    paperSize = "80mm",
    formatInput?: Partial<TicketFormat> | null
) {
    const format = normalizeTicketFormat(
        formatInput || { paper_size: paperSize === "58mm" ? "58mm" : "80mm" }
    );
    const bytes = [ESC, 0x40];
    let bold = false;
    for (const line of buildTicketLines(
        { ...data, labels: { ...receiptLabels(), ...data.labels } },
        format
    )) {
        if (Boolean(line.bold) !== bold) {
            bold = Boolean(line.bold);
            bytes.push(ESC, 0x45, bold ? 0x01 : 0x00);
        }
        bytes.push(...textBytes(line.text + "\n"));
    }
    if (bold) bytes.push(ESC, 0x45, 0x00);
    bytes.push(...textBytes("\n\n"));
    if (shouldOpenDrawer(format, Boolean(data.is_cash))) {
        bytes.push(...drawerKickBytes());
    }
    if (format.auto_cut) {
        // Cut: GS V 66 0
        bytes.push(GS, 0x56, 0x42, 0x00);
    }
    return new Uint8Array(bytes);
}

/**
 * Logo como raster ESC/POS (GS v 0) desde píxeles en escala de grises.
 * Puro y testeable; el navegador aporta los píxeles vía canvas.
 */
export function rasterBytesFromPixels(
    gray: ArrayLike<number>,
    width: number,
    height: number
): Uint8Array {
    const bytesPerRow = Math.ceil(width / 8);
    const bytes = [
        GS, 0x76, 0x30, 0x00,
        bytesPerRow & 0xff, (bytesPerRow >> 8) & 0xff,
        height & 0xff, (height >> 8) & 0xff,
    ];
    for (let y = 0; y < height; y++) {
        for (let byteIndex = 0; byteIndex < bytesPerRow; byteIndex++) {
            let byte = 0;
            for (let bit = 0; bit < 8; bit++) {
                const x = byteIndex * 8 + bit;
                if (x < width && gray[y * width + x] < 160) {
                    byte |= 0x80 >> bit;
                }
            }
            bytes.push(byte);
        }
    }
    return new Uint8Array(bytes);
}

/** Logo centrado para la térmica; null si no se puede cargar/dibujar. */
async function logoRasterBytes(
    logoUrl: string,
    paperSize: string
): Promise<Uint8Array | null> {
    try {
        if (typeof document === "undefined") return null;
        const img = new Image();
        img.crossOrigin = "anonymous";
        await new Promise((resolve, reject) => {
            img.onload = resolve;
            img.onerror = reject;
            img.src = logoUrl;
        });
        const maxDots = paperSize === "58mm" ? 384 : 576;
        const width = Math.min(maxDots / 2, img.naturalWidth || maxDots / 2);
        const height = Math.max(
            1,
            Math.round(((img.naturalHeight || width) / (img.naturalWidth || width)) * width)
        );
        const canvas = document.createElement("canvas");
        canvas.width = width;
        canvas.height = height;
        const ctx = canvas.getContext("2d");
        if (!ctx) return null;
        ctx.fillStyle = "#fff";
        ctx.fillRect(0, 0, width, height);
        ctx.drawImage(img, 0, 0, width, height);
        const pixels = ctx.getImageData(0, 0, width, height).data;
        const gray = new Uint8Array(width * height);
        for (let i = 0; i < gray.length; i++) {
            gray[i] =
                0.299 * pixels[i * 4] +
                0.587 * pixels[i * 4 + 1] +
                0.114 * pixels[i * 4 + 2];
        }
        // Centrar: ESC a 1 ... raster ... ESC a 0
        const raster = rasterBytesFromPixels(gray, width, height);
        const out = new Uint8Array(raster.length + 6);
        out.set([ESC, 0x61, 0x01], 0);
        out.set(raster, 3);
        out.set([ESC, 0x61, 0x00], raster.length + 3);
        return out;
    } catch {
        return null;
    }
}

function drawerKickBytes(pin = 2) {
    // ESC p m t1 t2 — kick drawer pin 2, ~50ms pulse
    return new Uint8Array([ESC, 0x70, pin === 5 ? 0x01 : 0x00, 0x19, 0xfa]);
}

export async function requestPrinter() {
    if (!navigator.usb) {
        throw new Error(i18n.t("receipt.printerUnsupported"));
    }
    const device = await navigator.usb.requestDevice({
        filters: [],
    });
    try {
        await configurePrinter(device);
        getPrinter.cached = device;
        return device;
    } catch (error) {
        if (device.opened) await device.close();
        throw error;
    }
}

async function configurePrinter(device) {
    await device.open();
    if (device.configuration === null) {
        await device.selectConfiguration(1);
    }

    let interfaceNumber = null;
    let endpointNumber = null;
    const interfaces = device.configuration?.interfaces ?? [];
    const candidates = interfaces.flatMap((iface) =>
        iface.alternates.map((alt) => ({ iface, alt }))
    );
    const candidate =
        candidates.find(({ alt }) => alt.interfaceClass === 7) ||
        candidates.find(({ alt }) => alt.endpoints.some((e) => e.direction === "out"));
    const endpoint = candidate?.alt.endpoints.find((e) => e.direction === "out");
    if (candidate && endpoint) {
        interfaceNumber = candidate.iface.interfaceNumber;
        endpointNumber = endpoint.endpointNumber;
    }
    if (interfaceNumber === null || endpointNumber === null) {
        throw new Error(i18n.t("receipt.printerNoInterface"));
    }
    await device.claimInterface(interfaceNumber);
    device._endpoint = endpointNumber;
}

const getPrinter: (() => Promise<USBDevice | null>) & { cached?: USBDevice } = Object.assign(async function getPrinterImpl() {
    if (getPrinter.cached && getPrinter.cached.opened) {
        return getPrinter.cached;
    }
    // Re-attach to previously granted device
    if (!navigator.usb) throw new Error(i18n.t("receipt.printerUnsupported"));
    const devices = await navigator.usb.getDevices();
    if (devices.length === 0) return null;
    const device = devices[0];
    try {
        await configurePrinter(device);
        getPrinter.cached = device;
        return device;
    } catch (error) {
        if (device.opened) await device.close();
        throw error;
    }
}, {});

/**
 * Print destination resolved from the shared printer settings. Network mode prints
 * server-side (any browser); usb mode uses WebUSB (Chromium only).
 */
let printerMode = "usb";

export function setPrinterMode(mode) {
    printerMode = mode === "network" ? "network" : "usb";
}

export function getPrinterMode() {
    return printerMode;
}

/**
 * POST the receipt to the server-side network printer. Resolves true on success.
 * Throws when the request fails or the printer is unreachable.
 */
async function printViaNetwork(
    routeName: string,
    invoice: string,
    payload?: Record<string, unknown>
) {
    try {
        await axios.post(route(routeName, invoice), payload ?? {}, {
            headers: { Accept: "application/json" },
        });

        return true;
    } catch (error) {
        const axiosError = error as { response?: { data?: { message?: string } } };
        const message =
            axiosError?.response?.data?.message ||
            (error instanceof Error ? error.message : "");

        throw new Error(message || i18n.t("receipt.printerSendFailed"));
    }
}

interface NetworkPrintOptions {
    networkRoute?: string;
    invoice?: string;
    payload?: Record<string, unknown>;
}

export async function printBytes(bytes, options: NetworkPrintOptions = {}) {
    if (printerMode === "network" && options.networkRoute && options.invoice) {
        return printViaNetwork(options.networkRoute, options.invoice, options.payload);
    }

    const device = await getPrinter();
    if (!device) throw new Error(i18n.t("receipt.printerNotConnected"));
    if (!device.opened || !device._endpoint) {
        throw new Error(i18n.t("receipt.printerNotReady"));
    }
    try {
        await device.transferOut(device._endpoint, bytes);
    } catch {
        getPrinter.cached = undefined;
        throw new Error(i18n.t("receipt.printerSendFailed"));
    }
}

export interface PrintReceiptOptions extends NetworkPrintOptions {
    format?: Partial<TicketFormat> | null;
}

export async function printReceipt(
    data: TicketData,
    paperSize,
    options: PrintReceiptOptions = {}
) {
    if (printerMode === "network" && options.networkRoute && options.invoice) {
        return printViaNetwork(options.networkRoute, options.invoice, options.payload);
    }

    const format = normalizeTicketFormat(
        options.format || { paper_size: paperSize === "58mm" ? "58mm" : "80mm" }
    );
    let bytes = buildReceiptBytes(data, format.paper_size, format);
    if (format.show_logo && data.logo_url) {
        const logo = await logoRasterBytes(data.logo_url, format.paper_size);
        if (logo) {
            // Tras ESC @ (init) va el logo, luego el resto del ticket.
            const merged = new Uint8Array(bytes.length + logo.length);
            merged.set(bytes.subarray(0, 2), 0);
            merged.set(logo, 2);
            merged.set(bytes.subarray(2), 2 + logo.length);
            bytes = merged;
        }
    }
    await printBytes(bytes, options);
}

/** Sin térmica conectada: el llamador decide el respaldo (diálogo). */
export class NoThermalPrinterError extends Error {}

/** ¿Hay una térmica ya autorizada/conectada sin pedir selector? */
export async function hasGrantedPrinter(): Promise<boolean> {
    if (printerMode === "network") return true;
    if (hasCachedPrinter()) return true;
    if (!navigator.usb) return false;
    try {
        return (await navigator.usb.getDevices()).length > 0;
    } catch {
        return false;
    }
}

/**
 * Impresión directa a la térmica, sin página/diálogo del navegador.
 * - Red: servidor. - USB: impresora ya autorizada; con allowRequest
 * (gesto del usuario) abre el selector WebUSB si aún no hay ninguna.
 * Lanza NoThermalPrinterError si no hay térmica: solo entonces el
 * llamador ofrece el respaldo con window.print().
 */
export async function printReceiptDirect(
    data: TicketData,
    options: PrintReceiptOptions & { allowRequest?: boolean } = {}
): Promise<"network" | "usb"> {
    const format = normalizeTicketFormat(options.format);
    if (printerMode === "network") {
        if (!options.networkRoute || !options.invoice) {
            throw new NoThermalPrinterError(i18n.t("receipt.printerNotConnected"));
        }
        await printViaNetwork(options.networkRoute, options.invoice, options.payload);
        return "network";
    }
    if (!(await hasGrantedPrinter())) {
        if (!options.allowRequest || !navigator.usb) {
            throw new NoThermalPrinterError(i18n.t("receipt.printerNotConnected"));
        }
        try {
            await requestPrinter();
        } catch {
            throw new NoThermalPrinterError(i18n.t("receipt.printerNotConnected"));
        }
    }
    await printReceipt(data, format.paper_size, { ...options, format });
    return "usb";
}

export async function kickDrawer(options: NetworkPrintOptions = {}) {
    if (printerMode === "network" && options.networkRoute && options.invoice) {
        return printViaNetwork(options.networkRoute, options.invoice, options.payload);
    }

    await printBytes(drawerKickBytes());
}

export async function disconnectPrinter() {
    if (getPrinter.cached) {
        try {
            await getPrinter.cached.close();
        } finally {
            getPrinter.cached = undefined;
        }
    }
}

export function hasCachedPrinter() {
    return Boolean(getPrinter.cached?.opened);
}

export { buildReceiptBytes, drawerKickBytes };
