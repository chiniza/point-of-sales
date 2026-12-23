import { useEffect, useMemo, useRef, useState } from "react";
import { Head, router, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import toast from "react-hot-toast";
import {
    IconBrandWhatsapp,
    IconEye,
    IconFileTypePdf,
    IconPrinter,
    IconPencil,
    IconPlus,
    IconShoppingCart,
    IconTrash,
    IconX,
} from "@tabler/icons-react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import PageHeader from "@/Components/UI/PageHeader";
import Button from "@/Components/UI/Button";
import Input from "@/Components/UI/Input";
import Select from "@/Components/UI/Select";
import Badge from "@/Components/UI/Badge";
import Modal from "@/Components/UI/Modal";
import ConfirmDialog from "@/Components/UI/ConfirmDialog";
import Field from "@/Components/UI/Field";
import Textarea from "@/Components/UI/Textarea";
import DateInput from "@/Components/UI/DateInput";
import Pagination from "@/Components/App/Pagination";
import Table from "@/Components/UI/Table";
import hasAnyPermission from "@/Utils/Permission";
import { formatCurrency, storeToday } from "@/Utils/format";

const STATUSES = ["borrador", "enviada", "aceptada", "vencida", "convertida"];
const TRANSITIONS = {
    borrador: ["enviada", "aceptada"],
    enviada: ["aceptada", "borrador"],
    aceptada: ["enviada"],
    vencida: [],
    convertida: [],
};
const TONES = {
    borrador: "slate",
    enviada: "warning",
    aceptada: "primary",
    vencida: "danger",
    convertida: "success",
};

const fmtDate = (value) => {
    if (!value) return "—";
    const [y, m, d] = String(value).slice(0, 10).split("-");
    return `${d}/${m}/${y}`;
};

const daysUntil = (value) => {
    if (!value) return null;
    const target = new Date(`${String(value).slice(0, 10)}T00:00:00`);
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    return Math.round((target.getTime() - today.getTime()) / 86400000);
};

export default function Index({
    quotations,
    summary = {},
    customers = [],
    products = [],
    filters = {} as any,
    defaultValidUntil = "",
}) {
    const { t } = useTranslation();
    const { auth, flash } = usePage().props as any;
    const canCreate = hasAnyPermission(["quotations-create"], null, auth);
    const canUpdate = hasAnyPermission(["quotations-update"], null, auth);
    const canConvert = hasAnyPermission(["quotations-convert"], null, auth);

    const [search, setSearch] = useState(filters.search || "");
    const [status, setStatus] = useState(filters.status || "");
    const [detail, setDetail] = useState(null);
    const [confirm, setConfirm] = useState(null); // { type, quotation }
    const [confirmLoading, setConfirmLoading] = useState(false);
    const firstSearch = useRef(true);

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    const applyFilters = (nextSearch, nextStatus) => {
        router.get(
            route("quotations.index"),
            { search: nextSearch || undefined, status: nextStatus || undefined },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    useEffect(() => {
        if (firstSearch.current) {
            firstSearch.current = false;
            return;
        }
        const id = setTimeout(() => applyFilters(search, status), 350);
        return () => clearTimeout(id);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const runConfirm = () => {
        if (!confirm) return;
        const q = confirm.quotation;
        setConfirmLoading(true);
        const done = {
            preserveScroll: true,
            onFinish: () => {
                setConfirmLoading(false);
                setConfirm(null);
            },
        };
        if (confirm.type === "convert") {
            router.post(route("quotations.convert", q.id), {}, done);
        } else if (confirm.type === "delete") {
            router.delete(route("quotations.destroy", q.id), done);
        } else if (confirm.type === "whatsapp") {
            router.post(route("quotations.whatsapp", q.id), {}, done);
        }
    };

    return (
        <DashboardLayout>
            <Head title={t("quotations.title")} />
            <PageHeader
                title={t("quotations.title")}
                actions={
                    canCreate && (
                        <Button onClick={() => setDetail({ __form: "new" })}>
                            <IconPlus size={18} />
                            {t("quotations.new")}
                        </Button>
                    )
                }
            />
            <div className="space-y-4 p-4">
                <div className="flex flex-wrap gap-2">
                    <Button variant="ghost" size="none"
                        type="button"
                        onClick={() => {
                            setStatus("");
                            applyFilters(search, "");
                        }}
                        className={`rounded-full border px-3 py-1.5 text-sm font-medium transition ${
                            status === ""
                                ? "border-primary-600 bg-primary-600 text-white"
                                : "border-slate-300 bg-white text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700"
                        }`}
                    >
                        {t("quotations.allStatuses")}
                    </Button>
                    {STATUSES.map((s) => (
                        <Button variant="ghost" size="none"
                            key={s}
                            type="button"
                            onClick={() => {
                                setStatus(s);
                                applyFilters(search, s);
                            }}
                            className={`rounded-full border px-3 py-1.5 text-sm font-medium transition ${
                                status === s
                                    ? "border-primary-600 bg-primary-600 text-white"
                                    : "border-slate-300 bg-white text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700"
                            }`}
                        >
                            {t(`quotations.statuses.${s}`)}
                            <span className="ml-1.5 opacity-70">{summary[s] ?? 0}</span>
                        </Button>
                    ))}
                </div>

                <div className="max-w-md">
                    <Input
                        placeholder={t("quotations.searchPlaceholder")}
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                    />
                </div>

                <Table.Card>
                    <Table>
                        <Table.Thead>
                            <Table.Tr>
                                <Table.Th>{t("quotations.folio")}</Table.Th>
                                <Table.Th>{t("quotations.customer")}</Table.Th>
                                <Table.Th>{t("quotations.branch")}</Table.Th>
                                <Table.Th>{t("quotations.validUntil")}</Table.Th>
                                <Table.Th>{t("quotations.status")}</Table.Th>
                                <Table.Th align="right">{t("quotations.total")}</Table.Th>
                                <Table.Th align="right">{t("quotations.actions")}</Table.Th>
                            </Table.Tr>
                        </Table.Thead>
                        <Table.Tbody>
                            {quotations.data.map((q) => {
                                const effective = q.effective_status || q.status;
                                const days = daysUntil(q.valid_until);
                                const transitions = TRANSITIONS[effective] || [];
                                return (
                                    <Table.Tr key={q.id}>
                                        <Table.Td>
                                            <div className="font-semibold text-slate-800 dark:text-slate-100">
                                                {q.folio}
                                            </div>
                                            <div className="text-xs text-slate-500 dark:text-slate-400">
                                                {fmtDate(q.created_at)}
                                            </div>
                                        </Table.Td>
                                        <Table.Td>
                                            <div>{q.customer?.name || t("quotations.publicCustomer")}</div>
                                            {q.customer?.rfc && (
                                                <div className="text-xs text-slate-500 dark:text-slate-400">
                                                    {q.customer.rfc}
                                                </div>
                                            )}
                                        </Table.Td>
                                        <Table.Td>
                                            {q.warehouse?.outlet?.name || q.warehouse?.name || "—"}
                                        </Table.Td>
                                        <Table.Td>
                                            <div>{fmtDate(q.valid_until)}</div>
                                            {days !== null && effective !== "convertida" && (
                                                <div
                                                    className={`text-xs ${
                                                        days < 0
                                                            ? "font-medium text-danger-600 dark:text-danger-400"
                                                            : days === 0
                                                              ? "font-medium text-warning-600 dark:text-warning-400"
                                                              : "text-slate-500 dark:text-slate-400"
                                                    }`}
                                                >
                                                    {days < 0
                                                        ? t("quotations.expiredAgo", { days: -days })
                                                        : days === 0
                                                          ? t("quotations.expiresToday")
                                                          : t("quotations.expiresIn", { days })}
                                                </div>
                                            )}
                                        </Table.Td>
                                        <Table.Td>
                                            <div className="flex items-center gap-2">
                                                <Badge tone={TONES[effective] || "slate"}>
                                                    {t(`quotations.statuses.${effective}`)}
                                                </Badge>
                                                {canUpdate && transitions.length > 0 && (
                                                    <Select
                                                        value=""
                                                        className="h-8 w-auto text-xs"
                                                        aria-label={t("quotations.status")}
                                                        onChange={(e) => {
                                                            if (!e.target.value) return;
                                                            router.patch(
                                                                route("quotations.status", q.id),
                                                                { status: e.target.value },
                                                                { preserveScroll: true },
                                                            );
                                                        }}
                                                    >
                                                        <option value="">···</option>
                                                        {transitions.map((s) => (
                                                            <option key={s} value={s}>
                                                                {t("quotations.markAs", {
                                                                    status: t(`quotations.statuses.${s}`),
                                                                })}
                                                            </option>
                                                        ))}
                                                    </Select>
                                                )}
                                            </div>
                                            {q.converted_transaction && (
                                                <div className="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                                    {t("quotations.convertedSale")}:{" "}
                                                    {q.converted_transaction.invoice}
                                                </div>
                                            )}
                                        </Table.Td>
                                        <Table.Td align="right">
                                            <span className="font-semibold text-slate-800 dark:text-slate-100">
                                                {formatCurrency(q.total)}
                                            </span>
                                        </Table.Td>
                                        <Table.Td align="right">
                                            <div className="flex justify-end gap-1">
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    iconOnly
                                                    title={t("quotations.view")}
                                                    onClick={() => setDetail(q)}
                                                >
                                                    <IconEye size={18} />
                                                </Button>
                                                <a
                                                    href={route("quotations.pdf", q.id)}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    title={t("quotations.pdf")}
                                                    className="inline-flex h-8 w-8 items-center justify-center rounded-lg text-slate-600 transition hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800"
                                                >
                                                    <IconFileTypePdf size={18} />
                                                </a>
                                                <a
                                                    href={`${route("quotations.ticket", q.id)}?print=1`}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    title={t("receipt.thermal")}
                                                    className="inline-flex h-8 w-8 items-center justify-center rounded-lg text-slate-600 transition hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800"
                                                >
                                                    <IconPrinter size={18} />
                                                </a>
                                                {canUpdate &&
                                                    q.customer?.no_telp &&
                                                    effective !== "convertida" && (
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            iconOnly
                                                            title={t("quotations.whatsapp")}
                                                            onClick={() =>
                                                                setConfirm({ type: "whatsapp", quotation: q })
                                                            }
                                                        >
                                                            <IconBrandWhatsapp size={18} />
                                                        </Button>
                                                    )}
                                                {canUpdate && effective !== "convertida" && (
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        iconOnly
                                                        title={t("quotations.edit")}
                                                        onClick={() => setDetail({ __form: "edit", ...q })}
                                                    >
                                                        <IconPencil size={18} />
                                                    </Button>
                                                )}
                                                {canConvert &&
                                                    effective !== "convertida" &&
                                                    effective !== "vencida" && (
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            iconOnly
                                                            title={t("quotations.convert")}
                                                            onClick={() =>
                                                                setConfirm({ type: "convert", quotation: q })
                                                            }
                                                        >
                                                            <IconShoppingCart size={18} />
                                                        </Button>
                                                    )}
                                                {canUpdate && effective !== "convertida" && (
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        iconOnly
                                                        title={t("quotations.delete")}
                                                        className="text-danger-600 hover:bg-danger-50 dark:text-danger-400 dark:hover:bg-danger-950/30"
                                                        onClick={() =>
                                                            setConfirm({ type: "delete", quotation: q })
                                                        }
                                                    >
                                                        <IconTrash size={18} />
                                                    </Button>
                                                )}
                                            </div>
                                        </Table.Td>
                                    </Table.Tr>
                                );
                            })}
                            {quotations.data.length === 0 && (
                                <Table.Empty
                                    colSpan={7}
                                    message={
                                        search || status
                                            ? t("quotations.emptyFiltered")
                                            : t("quotations.empty")
                                    }
                                />
                            )}
                        </Table.Tbody>
                    </Table>
                </Table.Card>
                <Pagination links={quotations.links} />
            </div>

            {detail && !detail.__form && (
                <DetailModal
                    quotation={detail}
                    onClose={() => setDetail(null)}
                    onEdit={
                        canUpdate && detail.effective_status !== "convertida"
                            ? () => setDetail({ __form: "edit", ...detail })
                            : null
                    }
                />
            )}
            {detail?.__form && (
                <QuotationFormModal
                    quotation={detail.__form === "edit" ? detail : null}
                    customers={customers}
                    products={products}
                    defaultValidUntil={defaultValidUntil}
                    onClose={() => setDetail(null)}
                />
            )}

            <ConfirmDialog
                open={!!confirm}
                onClose={() => setConfirm(null)}
                onConfirm={runConfirm}
                loading={confirmLoading}
                variant={confirm?.type === "delete" ? "danger" : "primary"}
                title={
                    confirm?.type === "convert"
                        ? t("quotations.convertConfirmTitle")
                        : confirm?.type === "delete"
                          ? t("quotations.deleteConfirmTitle")
                          : t("quotations.whatsappConfirmTitle")
                }
                description={
                    confirm?.type === "convert"
                        ? t("quotations.convertConfirm")
                        : confirm?.type === "delete"
                          ? t("quotations.deleteConfirm", { folio: confirm.quotation.folio })
                          : confirm
                            ? t("quotations.whatsappConfirm", { folio: confirm.quotation.folio })
                            : ""
                }
                confirmLabel={
                    confirm?.type === "convert"
                        ? t("quotations.convert")
                        : confirm?.type === "delete"
                          ? t("quotations.delete")
                          : t("quotations.whatsapp")
                }
            />
        </DashboardLayout>
    );
}

function DetailModal({ quotation: q, onClose, onEdit }: any) {
    const { t } = useTranslation();
    const effective = q.effective_status || q.status;
    return (
        <Modal
            open
            onClose={onClose}
            size="2xl"
            title={`${t("quotations.title")} ${q.folio}`}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        {t("quotations.close")}
                    </Button>
                    <a
                        href={route("quotations.pdf", q.id)}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex h-10 items-center gap-2 rounded-lg border border-slate-300 bg-white px-4 text-sm font-medium text-slate-700 transition hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700"
                    >
                        <IconFileTypePdf size={18} />
                        {t("quotations.pdf")}
                    </a>
                    {onEdit && (
                        <Button onClick={onEdit}>
                            <IconPencil size={18} />
                            {t("quotations.edit")}
                        </Button>
                    )}
                </>
            }
        >
            <div className="space-y-4">
                <div className="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                    <div>
                        <div className="text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                            {t("quotations.customer")}
                        </div>
                        <div className="font-medium text-slate-800 dark:text-slate-100">
                            {q.customer?.name || t("quotations.publicCustomer")}
                        </div>
                        {q.customer?.rfc && (
                            <div className="text-xs text-slate-500 dark:text-slate-400">{q.customer.rfc}</div>
                        )}
                        {q.customer?.no_telp && (
                            <div className="text-xs text-slate-500 dark:text-slate-400">{q.customer.no_telp}</div>
                        )}
                    </div>
                    <div>
                        <div className="text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                            {t("quotations.status")}
                        </div>
                        <Badge tone={TONES[effective] || "slate"}>
                            {t(`quotations.statuses.${effective}`)}
                        </Badge>
                        {q.converted_transaction && (
                            <div className="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                {t("quotations.convertedSale")}: {q.converted_transaction.invoice}
                            </div>
                        )}
                    </div>
                    <div>
                        <div className="text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                            {t("quotations.validUntil")}
                        </div>
                        <div className="font-medium text-slate-800 dark:text-slate-100">
                            {fmtDate(q.valid_until)}
                        </div>
                        <div className="text-xs text-slate-500 dark:text-slate-400">
                            {t("quotations.createdOn")} {fmtDate(q.created_at)}
                        </div>
                    </div>
                    <div>
                        <div className="text-xs uppercase tracking-wide text-slate-500 dark:text-slate-400">
                            {t("quotations.branch")}
                        </div>
                        <div className="font-medium text-slate-800 dark:text-slate-100">
                            {q.warehouse?.outlet?.name || q.warehouse?.name || "—"}
                        </div>
                        <div className="text-xs text-slate-500 dark:text-slate-400">
                            {t("quotations.createdBy")}: {q.creator?.name || "—"}
                            {q.price_list && ` · ${t("quotations.priceList")}: ${q.price_list.name}`}
                        </div>
                    </div>
                </div>

                <Table.Card>
                    <Table>
                        <Table.Thead>
                            <Table.Tr>
                                <Table.Th>{t("quotations.product")}</Table.Th>
                                <Table.Th align="center">{t("quotations.qty")}</Table.Th>
                                <Table.Th align="right">{t("quotations.unitPrice")}</Table.Th>
                                <Table.Th align="center">{t("quotations.tax")}</Table.Th>
                                <Table.Th align="right">{t("quotations.lineTotal")}</Table.Th>
                            </Table.Tr>
                        </Table.Thead>
                        <Table.Tbody>
                            {(q.items || []).map((item) => (
                                <Table.Tr key={item.id}>
                                    <Table.Td>{item.description}</Table.Td>
                                    <Table.Td align="center">{item.qty}</Table.Td>
                                    <Table.Td align="right">{formatCurrency(item.unit_price)}</Table.Td>
                                    <Table.Td align="center">{Number(item.tax_rate)}%</Table.Td>
                                    <Table.Td align="right">{formatCurrency(item.line_total)}</Table.Td>
                                </Table.Tr>
                            ))}
                        </Table.Tbody>
                    </Table>
                </Table.Card>

                <div className="ml-auto w-64 space-y-1 text-sm">
                    <div className="flex justify-between">
                        <span className="text-slate-500 dark:text-slate-400">{t("quotations.subtotal")}</span>
                        <span>{formatCurrency(q.subtotal)}</span>
                    </div>
                    <div className="flex justify-between">
                        <span className="text-slate-500 dark:text-slate-400">{t("quotations.tax")}</span>
                        <span>{formatCurrency(q.tax_total)}</span>
                    </div>
                    {Number(q.discount) > 0 && (
                        <div className="flex justify-between">
                            <span className="text-slate-500 dark:text-slate-400">{t("quotations.discount")}</span>
                            <span>-{formatCurrency(q.discount)}</span>
                        </div>
                    )}
                    <div className="flex justify-between border-t border-slate-200 pt-2 text-base font-bold text-slate-800 dark:border-slate-700 dark:text-slate-100">
                        <span>{t("quotations.total")}</span>
                        <span>{formatCurrency(q.total)}</span>
                    </div>
                </div>

                {q.note && (
                    <div className="rounded-lg bg-slate-50 p-3 text-sm text-slate-700 dark:bg-slate-800 dark:text-slate-200">
                        <span className="font-medium">{t("quotations.note")}:</span> {q.note}
                    </div>
                )}
            </div>
        </Modal>
    );
}

function QuotationFormModal({ quotation, customers, products, defaultValidUntil, onClose }: any) {
    const { t } = useTranslation();
    const isEdit = !!quotation;
    const [customerId, setCustomerId] = useState(quotation?.customer_id ? String(quotation.customer_id) : "");
    const [validUntil, setValidUntil] = useState(
        quotation?.valid_until ? String(quotation.valid_until).slice(0, 10) : defaultValidUntil,
    );
    const [note, setNote] = useState(quotation?.note || "");
    const [discount, setDiscount] = useState(quotation?.discount ?? 0);
    const [items, setItems] = useState(
        quotation?.items?.length
            ? quotation.items.map((i) => ({
                  product_id: i.product_id ? String(i.product_id) : "",
                  qty: i.qty,
                  unit_price: i.unit_price,
                  touched: true,
              }))
            : [{ product_id: "", qty: 1, unit_price: "", touched: false }],
    );
    const [errors, setErrors] = useState<any>({});
    const [processing, setProcessing] = useState(false);

    const customer = customers.find((c) => String(c.id) === customerId);
    const priceFor = (product) =>
        customer?.price_list_id && product.prices?.[customer.price_list_id] !== undefined
            ? product.prices[customer.price_list_id]
            : product.sell_price;

    const changeCustomer = (value) => {
        setCustomerId(value);
        const next = customers.find((c) => String(c.id) === value);
        setItems((rows) =>
            rows.map((row) => {
                if (row.touched || !row.product_id) return row;
                const product = products.find((p) => String(p.id) === row.product_id);
                if (!product) return row;
                return {
                    ...row,
                    unit_price:
                        next?.price_list_id && product.prices?.[next.price_list_id] !== undefined
                            ? product.prices[next.price_list_id]
                            : product.sell_price,
                };
            }),
        );
    };

    const changeItem = (idx, patch) =>
        setItems((rows) => rows.map((row, i) => (i === idx ? { ...row, ...patch } : row)));

    const totals = useMemo(() => {
        let gross = 0;
        let tax = 0;
        items.forEach((row) => {
            const product = products.find((p) => String(p.id) === row.product_id);
            if (!product) return;
            const line = (Number(row.unit_price) || 0) * (Number(row.qty) || 0);
            const rate = Number(product.tax_rate) || 0;
            gross += line;
            tax += rate > 0 ? Math.round(line - line / (1 + rate / 100)) : 0;
        });
        return { gross, tax, subtotal: gross - tax, total: gross - (Number(discount) || 0) };
    }, [items, products, discount]);

    const submit = (e) => {
        e.preventDefault();
        const validItems = items.filter((i) => i.product_id && Number(i.qty) > 0);
        if (validItems.length === 0) {
            setErrors({ items: t("quotations.addAtLeastOne") });
            return;
        }
        if (Number(discount) > totals.gross) {
            setErrors({ discount: t("quotations.discountTooBig") });
            return;
        }
        setProcessing(true);
        const payload = {
            customer_id: customerId || null,
            valid_until: validUntil || null,
            note: note || null,
            discount: Number(discount) || 0,
            items: validItems.map((i) => ({
                product_id: Number(i.product_id),
                qty: Number(i.qty),
                unit_price: i.unit_price === "" ? null : Number(i.unit_price),
            })),
        };
        const options = {
            preserveScroll: true,
            onSuccess: onClose,
            onError: (errs) => setErrors(errs),
            onFinish: () => setProcessing(false),
        };
        if (isEdit) {
            router.put(route("quotations.update", quotation.id), payload, options);
        } else {
            router.post(route("quotations.store"), payload, options);
        }
    };

    return (
        <Modal
            open
            onClose={onClose}
            size="3xl"
            title={isEdit ? `${t("quotations.edit")} ${quotation.folio}` : t("quotations.new")}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose} disabled={processing}>
                        {t("quotations.cancel")}
                    </Button>
                    <Button onClick={submit} loading={processing}>
                        {isEdit ? t("quotations.saveChanges") : t("quotations.create")}
                    </Button>
                </>
            }
        >
            <form onSubmit={submit} className="space-y-4">
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={t("quotations.customer")} error={errors.customer_id}>
                        <Select value={customerId} onChange={(e) => changeCustomer(e.target.value)}>
                            <option value="">{t("quotations.noCustomer")}</option>
                            {customers.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.name}
                                    {c.price_list ? ` · ${c.price_list.name}` : ""}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field label={t("quotations.validUntil")} error={errors.valid_until}>
                        <DateInput
                            value={validUntil}
                            min={isEdit ? undefined : storeToday()}
                            onChange={(e) => setValidUntil(e.target.value)}
                        />
                    </Field>
                </div>

                <div className="space-y-2">
                    <div className="grid grid-cols-[1fr_80px_130px_110px_36px] gap-2 text-xs font-medium uppercase tracking-wide text-slate-500 dark:text-slate-400">
                        <span>{t("quotations.product")}</span>
                        <span>{t("quotations.qty")}</span>
                        <span>{t("quotations.unitPrice")}</span>
                        <span className="text-right">{t("quotations.lineTotal")}</span>
                        <span />
                    </div>
                    {items.map((row, idx) => (
                        <div key={idx} className="grid grid-cols-[1fr_80px_130px_110px_36px] items-center gap-2">
                            <Select
                                value={row.product_id}
                                onChange={(e) => {
                                    const product = products.find((p) => String(p.id) === e.target.value);
                                    changeItem(idx, {
                                        product_id: e.target.value,
                                        unit_price: product ? priceFor(product) : "",
                                        touched: false,
                                    });
                                }}
                            >
                                <option value="">{t("quotations.selectProduct")}</option>
                                {products.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.title} — {formatCurrency(priceFor(p))}
                                    </option>
                                ))}
                            </Select>
                            <Input
                                type="number"
                                min="1"
                                value={row.qty}
                                onChange={(e) => changeItem(idx, { qty: e.target.value })}
                            />
                            <Input
                                type="number"
                                min="0"
                                value={row.unit_price}
                                onChange={(e) =>
                                    changeItem(idx, { unit_price: e.target.value, touched: true })
                                }
                            />
                            <div className="text-right text-sm font-medium text-slate-700 dark:text-slate-200">
                                {formatCurrency((Number(row.unit_price) || 0) * (Number(row.qty) || 0))}
                            </div>
                            <Button
                                variant="ghost"
                                size="sm"
                                iconOnly
                                title={t("quotations.removeItem")}
                                disabled={items.length === 1}
                                onClick={() => setItems(items.filter((_, i) => i !== idx))}
                            >
                                <IconX size={16} />
                            </Button>
                        </div>
                    ))}
                    {errors.items && <p className="text-sm text-danger-600 dark:text-danger-400">{errors.items}</p>}
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() =>
                            setItems([...items, { product_id: "", qty: 1, unit_price: "", touched: false }])
                        }
                    >
                        <IconPlus size={16} />
                        {t("quotations.addItem")}
                    </Button>
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={t("quotations.note")} error={errors.note}>
                        <Textarea
                            value={note}
                            placeholder={t("quotations.notePlaceholder")}
                            onChange={(e) => setNote(e.target.value)}
                            rows={3}
                        />
                    </Field>
                    <div className="space-y-2">
                        <Field label={t("quotations.discount")} error={errors.discount}>
                            <Input
                                type="number"
                                min="0"
                                value={discount}
                                onChange={(e) => setDiscount(e.target.value)}
                            />
                        </Field>
                        <div className="space-y-1 text-sm">
                            <div className="flex justify-between">
                                <span className="text-slate-500 dark:text-slate-400">
                                    {t("quotations.subtotal")}
                                </span>
                                <span>{formatCurrency(totals.subtotal)}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-slate-500 dark:text-slate-400">{t("quotations.tax")}</span>
                                <span>{formatCurrency(totals.tax)}</span>
                            </div>
                            <div className="flex justify-between border-t border-slate-200 pt-2 text-base font-bold text-slate-800 dark:border-slate-700 dark:text-slate-100">
                                <span>{t("quotations.totalPreview")}</span>
                                <span>{formatCurrency(Math.max(0, totals.total))}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </Modal>
    );
}
