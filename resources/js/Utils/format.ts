import i18n from "@/i18n";

// TMHC/MX: moneda MXN. Todo el sistema guarda montos como enteros
// (bigInteger en BD: buy_price/sell_price, totales, tax_total), es decir
// pesos enteros sin centavos; por eso 0 decimales. Si algún día se
// necesitan centavos hay que migrar los montos, no solo este formato.
const currencyFormatterOptions: Intl.NumberFormatOptions = {
    style: "currency",
    currency: "MXN",
    currencyDisplay: "narrowSymbol",
    minimumFractionDigits: 0,
    maximumFractionDigits: 0,
};

// Hora de tienda TMHC: todo se muestra en America/Monterrey, no en la
// zona del dispositivo (una tablet en UTC no debe correr el ticket 6 h).
// Debe coincidir con APP_TIMEZONE del backend (config/app.php).
export const STORE_TIME_ZONE = "America/Monterrey";

const numberFormatters = new Map<string, Intl.NumberFormat>();
const dateFormatters = new Map<string, Intl.DateTimeFormat>();

const dateComponentKeys = [
    "weekday",
    "era",
    "year",
    "month",
    "day",
    "hour",
    "minute",
    "second",
    "timeZoneName",
];

function activeLocale() {
    return i18n.language === "en" ? "en-GB" : "es-MX";
}

function numberFormatter(options: Intl.NumberFormatOptions = {}) {
    const locale = activeLocale();
    const key = `${locale}:${JSON.stringify(options)}`;
    let formatter = numberFormatters.get(key);
    if (!formatter) {
        formatter = new Intl.NumberFormat(locale, options);
        numberFormatters.set(key, formatter);
    }
    return formatter;
}

function dateFormatter(options: Intl.DateTimeFormatOptions) {
    const locale = activeLocale();
    const key = `${locale}:${JSON.stringify(options)}`;
    let formatter = dateFormatters.get(key);
    if (!formatter) {
        formatter = new Intl.DateTimeFormat(locale, options);
        dateFormatters.set(key, formatter);
    }
    return formatter;
}

function resolveDateOptions(
    defaults: Intl.DateTimeFormatOptions,
    options: Intl.DateTimeFormatOptions = {}
) {
    const next = { ...(options || {}) };
    const hasStyle = "dateStyle" in next || "timeStyle" in next;
    const hasComponent = dateComponentKeys.some((key) => key in next);
    const merged = { timeZone: STORE_TIME_ZONE, ...defaults, ...next };

    if (hasStyle) {
        dateComponentKeys.forEach((key) => delete merged[key]);
    }

    if (hasComponent && !hasStyle) {
        delete merged.dateStyle;
        delete merged.timeStyle;
    }

    return merged;
}

function toDate(value) {
    if (!value) return null;
    if (value instanceof Date) {
        return Number.isNaN(value.getTime()) ? null : value;
    }
    const text = String(value).trim();
    // Fecha sola (YYYY-MM-DD): es fecha de calendario de la tienda, no
    // medianoche UTC (que en Monterrey sería el día anterior 18:00).
    if (/^\d{4}-\d{2}-\d{2}$/.test(text)) {
        const date = new Date(`${text}T12:00:00Z`);
        return Number.isNaN(date.getTime()) ? null : date;
    }
    // Datetime sin offset (lo que formatea el backend en hora tienda):
    // se interpreta como hora de pared America/Monterrey (-06:00 fijo,
    // sin horario de verano desde 2022), no como hora del dispositivo.
    const naive = text.match(
        /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?)$/
    );
    const date = new Date(naive ? `${naive[1]}T${naive[2]}-06:00` : text);
    return Number.isNaN(date.getTime()) ? null : date;
}

// Hoy en la tienda (YYYY-MM-DD), para defaults de fecha de pago/vigencia.
// new Date().toISOString().slice(0, 10) da la fecha UTC: en la noche de
// Monterrey ya es "mañana" y el pago quedaba fechado un día después.
export function storeToday(now: Date = new Date()): string {
    return new Intl.DateTimeFormat("en-CA", {
        timeZone: STORE_TIME_ZONE,
        year: "numeric",
        month: "2-digit",
        day: "2-digit",
    }).format(now);
}

export function formatCurrency(value: unknown = 0) {
    return numberFormatter(currencyFormatterOptions).format(Number(value ?? 0));
}

export function formatNumber(
    value: unknown = 0,
    options: Intl.NumberFormatOptions = {}
) {
    return numberFormatter(options).format(Number(value ?? 0));
}

export function formatPercentage(value = 0) {
    return formatNumber(value, {
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });
}

export function formatDate(
    value,
    options: Intl.DateTimeFormatOptions = {}
) {
    const date = toDate(value);
    if (!date) return "-";
    return dateFormatter(
        resolveDateOptions(
            {
                day: "2-digit",
                month: "short",
                year: "numeric",
            },
            options
        )
    ).format(date);
}

export function formatDateTime(
    value,
    options: Intl.DateTimeFormatOptions = {}
) {
    const date = toDate(value);
    if (!date) return "-";
    return dateFormatter(
        resolveDateOptions(
            {
                dateStyle: "full",
                timeStyle: "short",
            },
            options
        )
    ).format(date);
}

export function formatTime(
    value,
    options: Intl.DateTimeFormatOptions = {}
) {
    const date = toDate(value);
    if (!date) return "-";
    return dateFormatter(
        resolveDateOptions(
            {
                hour: "2-digit",
                minute: "2-digit",
            },
            options
        )
    ).format(date);
}

// Fechas parciales de releases/roadmap: "2026", "2026-08" o fecha completa.
// Vive aquí (utilidad compartida) para no definir formateadores locales en páginas.
export function formatPartialDate(value, lang) {
    const locale = lang === "en" ? "en-US" : lang === "id" ? "id-ID" : "es-MX";
    if (/^\d{4}$/.test(value)) return value;
    const [year, month, day] = String(value).split("-").map(Number);
    const options: Intl.DateTimeFormatOptions = day
        ? { day: "numeric", month: "short", year: "numeric" }
        : { month: "short", year: "numeric" };
    return new Intl.DateTimeFormat(locale, options).format(
        new Date(year, month - 1, day || 1)
    );
}

export function formatLongPartialDate(value, lang) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return formatPartialDate(value, lang);
    const locale = lang === "en" ? "en-US" : lang === "id" ? "id-ID" : "es-MX";
    const [year, month, day] = String(value).split("-").map(Number);
    return new Intl.DateTimeFormat(locale, {
        day: "numeric",
        month: "long",
        year: "numeric",
    }).format(new Date(year, month - 1, day));
}
