import { useMemo, useState } from "react";
import { router } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import toast from "react-hot-toast";
import Button from "@/Components/UI/Button";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import Select from "@/Components/UI/Select";
import Switch from "@/Components/UI/Switch";
import Textarea from "@/Components/UI/Textarea";
import { formatCurrency } from "@/Utils/format";
import {
    buildTicketLines,
    charsPerLine,
    getLocalCaja,
    normalizeTicketFormat,
    setLocalCaja,
    type TicketFormat,
    type TicketFormats,
} from "@/Utils/ticketFormat";

const TOGGLES: { key: keyof TicketFormat; labelKey: string }[] = [
    { key: "show_logo", labelKey: "showLogo" },
    { key: "show_customer", labelKey: "showCustomer" },
    { key: "show_seller", labelKey: "showSeller" },
    { key: "show_branch", labelKey: "showBranch" },
    { key: "show_tax", labelKey: "showTax" },
    { key: "show_shipping", labelKey: "showShipping" },
    { key: "show_delivery", labelKey: "showDelivery" },
    { key: "show_rental", labelKey: "showRental" },
    { key: "auto_cut", labelKey: "autoCut" },
];

/**
 * Editor de formato de ticket por sucursal/caja con vista previa fiel:
 * renderiza las mismas líneas (buildTicketLines) que salen por ESC/POS
 * en 58mm u 80mm según el perfil que se esté editando.
 */
export default function TicketFormatEditor({
    outlets = [],
    selectedOutletId = null,
    ticketFormats,
    ticketStore,
}: {
    outlets?: { id: number; code: string; name: string }[];
    selectedOutletId?: number | null;
    ticketFormats?: TicketFormats;
    ticketStore?: {
        name?: string;
        address?: string;
        phone?: string;
        logo?: string | null;
        branch?: string | null;
    };
}) {
    const { t } = useTranslation();
    const cajas = useMemo(
        () => Object.keys(ticketFormats?.cajas || {}),
        [ticketFormats]
    );
    const [caja, setCaja] = useState("");
    const [newCaja, setNewCaja] = useState("");
    const [localCaja, setLocalCajaState] = useState(() => getLocalCaja());
    const [saving, setSaving] = useState(false);
    const [format, setFormat] = useState<TicketFormat>(() =>
        normalizeTicketFormat(ticketFormats?.default)
    );

    const selectCaja = (name: string) => {
        setCaja(name);
        setFormat(
            normalizeTicketFormat(
                name && name !== "__new"
                    ? ticketFormats?.cajas?.[name]
                    : ticketFormats?.default
            )
        );
    };

    const changeOutlet = (outletId: string) => {
        router.get(
            route("settings.printer"),
            outletId ? { outlet_id: outletId } : {},
            { preserveScroll: true }
        );
    };

    const save = () => {
        const cajaName = caja === "__new" ? newCaja.trim() : caja;
        if (caja === "__new" && !cajaName) {
            toast.error(t("settings.printer.format.cajaName"));
            return;
        }
        setSaving(true);
        router.post(
            route("settings.printer.update"),
            {
                outlet_id: selectedOutletId,
                caja: cajaName || null,
                ticket_format: { ...format },
            },
            {
                preserveScroll: true,
                onSuccess: () => toast.success(t("settings.printer.format.saved")),
                onError: () => toast.error(t("common.messages.saveFailed")),
                onFinish: () => setSaving(false),
            }
        );
    };

    const previewLines = useMemo(
        () =>
            buildTicketLines(
                {
                    store_name: ticketStore?.name || "Tienda Médica Health Care",
                    store_address: ticketStore?.address || "",
                    store_phone: ticketStore?.phone || "",
                    branch_name: ticketStore?.branch || null,
                    header_text: format.header_text,
                    footer_text: format.footer_text,
                    invoice: "VH-000123",
                    created_at: "22/12/2026, 04:30 p.m.",
                    seller_name: t("settings.printer.format.sampleSeller"),
                    customer_name: t("settings.printer.format.sampleCustomer"),
                    items: [
                        {
                            qty: 1,
                            name: t("settings.printer.format.sampleItem"),
                            price: 1849,
                        },
                        {
                            qty: 2,
                            name: t("settings.printer.format.sampleItem2"),
                            price: 398,
                        },
                    ],
                    money: formatCurrency,
                    subtotal: 1937,
                    tax_total: 310,
                    shipping_cost: 99,
                    grand_total: 2346,
                    payment_method_label: t("transactions.paymentMethods.cash"),
                    cash_received: 2500,
                    change: 154,
                    is_cash: true,
                    delivery: {
                        type_label: t("receipt.deliveryLocal"),
                        recipient_name: t("settings.printer.format.sampleCustomer"),
                        street: "Canadá 206",
                        colonia: "Vista Hermosa",
                        municipio: "Monterrey",
                        cp: "64620",
                        shipping_cost: 99,
                        included: true,
                    },
                    rental: [
                        { label: "Renta silla de ruedas (7 x día $80.00)", amount: 560 },
                        { label: "Depósito en garantía", amount: 1000 },
                    ],
                    labels: {
                        branch: t("receipt.branch"),
                        seller: t("receipt.seller"),
                        customer: t("receipt.customer"),
                        tax: t("receipt.vat"),
                    },
                },
                format
            ),
        [format, ticketStore, t]
    );

    const chars = charsPerLine(format);
    const paperPx = format.paper_size === "58mm" ? 219 : 302;
    const fontSize = Math.max(7, (paperPx - 24) / (chars * 0.6));

    return (
        <section className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6 space-y-5">
            <div>
                <h2 className="text-lg font-semibold text-slate-900 dark:text-white">
                    {t("settings.printer.format.title")}
                </h2>
                <p className="text-sm text-slate-500 dark:text-slate-400">
                    {t("settings.printer.format.subtitle")}
                </p>
            </div>

            <div className="grid gap-6 lg:grid-cols-[1fr_auto]">
                <div className="space-y-4">
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label={t("settings.printer.format.branch")}>
                            <Select
                                value={selectedOutletId ?? ""}
                                onChange={(e) => changeOutlet(e.target.value)}
                                className="h-11"
                            >
                                {outlets.length === 0 && (
                                    <option value="">
                                        {t("settings.printer.format.allBranches")}
                                    </option>
                                )}
                                {outlets.map((outlet) => (
                                    <option key={outlet.id} value={outlet.id}>
                                        {outlet.name}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                        <Field label={t("settings.printer.format.caja")}>
                            <Select
                                value={caja}
                                onChange={(e) => selectCaja(e.target.value)}
                                className="h-11"
                            >
                                <option value="">
                                    {t("settings.printer.format.cajaDefault")}
                                </option>
                                {cajas.map((name) => (
                                    <option key={name} value={name}>
                                        {name}
                                    </option>
                                ))}
                                <option value="__new">
                                    {t("settings.printer.format.cajaNew")}
                                </option>
                            </Select>
                        </Field>
                    </div>

                    {caja === "__new" && (
                        <Field label={t("settings.printer.format.cajaName")}>
                            <Input
                                value={newCaja}
                                onChange={(e) => setNewCaja(e.target.value)}
                                placeholder="Caja 1"
                                maxLength={60}
                            />
                        </Field>
                    )}

                    <div className="grid gap-3 sm:grid-cols-3">
                        <Field label={t("settings.printer.paperSize")}>
                            <Select
                                value={format.paper_size}
                                onChange={(e) =>
                                    setFormat({
                                        ...format,
                                        paper_size: e.target.value as TicketFormat["paper_size"],
                                    })
                                }
                                className="h-11"
                            >
                                <option value="80mm">80 mm</option>
                                <option value="58mm">58 mm</option>
                            </Select>
                        </Field>
                        <Field label={t("settings.printer.format.charsPerLine")}>
                            <Input
                                type="number"
                                min="0"
                                max="64"
                                value={format.chars_per_line}
                                onChange={(e) =>
                                    setFormat({
                                        ...format,
                                        chars_per_line: Number(e.target.value) || 0,
                                    })
                                }
                            />
                        </Field>
                        <Field label={t("settings.printer.format.openDrawer")}>
                            <Select
                                value={format.open_drawer}
                                onChange={(e) =>
                                    setFormat({
                                        ...format,
                                        open_drawer: e.target.value as TicketFormat["open_drawer"],
                                    })
                                }
                                className="h-11"
                            >
                                <option value="cash">
                                    {t("settings.printer.format.drawerCash")}
                                </option>
                                <option value="always">
                                    {t("settings.printer.format.drawerAlways")}
                                </option>
                                <option value="never">
                                    {t("settings.printer.format.drawerNever")}
                                </option>
                            </Select>
                        </Field>
                    </div>

                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field
                            label={t("settings.printer.format.header")}
                            hint={t("settings.printer.format.headerHint")}
                        >
                            <Textarea
                                value={format.header_text}
                                onChange={(e) =>
                                    setFormat({ ...format, header_text: e.target.value })
                                }
                                rows={2}
                                maxLength={500}
                            />
                        </Field>
                        <Field
                            label={t("settings.printer.format.footer")}
                            hint={t("settings.printer.format.footerHint")}
                        >
                            <Textarea
                                value={format.footer_text}
                                onChange={(e) =>
                                    setFormat({ ...format, footer_text: e.target.value })
                                }
                                rows={2}
                                maxLength={500}
                            />
                        </Field>
                    </div>

                    <div className="grid gap-2 sm:grid-cols-2">
                        {TOGGLES.map(({ key, labelKey }) => (
                            <Switch
                                key={key}
                                checked={Boolean(format[key])}
                                onChange={(e) =>
                                    setFormat({ ...format, [key]: e.target.checked })
                                }
                                label={t(`settings.printer.format.${labelKey}`)}
                            />
                        ))}
                    </div>

                    <Field
                        label={t("settings.printer.format.thisComputer")}
                        hint={t("settings.printer.format.thisComputerHint")}
                    >
                        <Select
                            value={localCaja}
                            onChange={(e) => {
                                setLocalCaja(e.target.value);
                                setLocalCajaState(e.target.value);
                            }}
                            className="h-11"
                        >
                            <option value="">
                                {t("settings.printer.format.cajaDefault")}
                            </option>
                            {cajas.map((name) => (
                                <option key={name} value={name}>
                                    {name}
                                </option>
                            ))}
                        </Select>
                    </Field>

                    <Button type="button" onClick={save} disabled={saving} loading={saving}>
                        {t("settings.printer.format.save")}
                    </Button>
                </div>

                <div className="space-y-2">
                    <p className="text-sm font-medium text-slate-700 dark:text-slate-300">
                        {t("settings.printer.format.preview")} · {format.paper_size} · {chars}{" "}
                        {t("settings.printer.format.charsPerLine").split(" (")[0].toLowerCase()}
                    </p>
                    <div
                        className="mx-auto bg-white text-black shadow-md border border-slate-200"
                        style={{ width: format.paper_size, padding: "4mm 3mm" }}
                        aria-label={t("settings.printer.format.preview")}
                    >
                        {format.show_logo && ticketStore?.logo && (
                            <img
                                src={ticketStore.logo}
                                alt=""
                                className="mx-auto mb-1 max-h-[18mm] max-w-[55%] object-contain"
                            />
                        )}
                        <pre
                            className="whitespace-pre font-mono leading-tight"
                            style={{ fontSize: `${fontSize}px` }}
                        >
                            {previewLines.map((line, index) => (
                                <span
                                    key={index}
                                    className={line.bold ? "font-bold" : undefined}
                                >
                                    {line.text}
                                    {"\n"}
                                </span>
                            ))}
                        </pre>
                    </div>
                    <p className="text-xs text-slate-500 dark:text-slate-400 text-center">
                        {t("settings.printer.format.previewHint")}
                    </p>
                </div>
            </div>
        </section>
    );
}
