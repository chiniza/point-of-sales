import { useState } from "react";
import { Head, router, useForm } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import DashboardLayout from "@/Layouts/DashboardLayout";
import PageHeader from "@/Components/UI/PageHeader";
import Button from "@/Components/UI/Button";
import Input from "@/Components/UI/Input";
import Select from "@/Components/UI/Select";
import Badge from "@/Components/UI/Badge";
import Pagination from "@/Components/App/Pagination";
import Table from "@/Components/UI/Table";
import DateInput from "@/Components/UI/DateInput";

const money = (v) =>
    `$${Number(v || 0).toLocaleString("es-MX", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

export default function Index({ quotations, customers = [], products = [], filters = {} as any }) {
    const { t } = useTranslation();
    const [search, setSearch] = useState(filters.search || "");
    const [items, setItems] = useState([{ product_id: "", qty: 1 }]);
    const form = useForm({ customer_id: "", valid_until: "", note: "", discount: 0 });

    const submit = (e) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            customer_id: data.customer_id || null,
            items: items.filter((i) => i.product_id),
        }));
        form.post(route("quotations.store"), {
            preserveScroll: true,
            onSuccess: () => { form.reset(); setItems([{ product_id: "", qty: 1 }]); },
        });
    };

    return (
        <DashboardLayout>
            <Head title={t("quotations.title")} />
            <PageHeader title={t("quotations.title")} />
            <div className="grid gap-6 lg:grid-cols-3 p-4">
                <form onSubmit={submit} className="space-y-3 rounded-xl border p-4 h-fit">
                    <h2 className="font-semibold">{t("quotations.new")}</h2>
                    <Select value={form.data.customer_id} onChange={(e) => form.setData("customer_id", e.target.value)}>
                        <option value="">{t("quotations.customer")}</option>
                        {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                    </Select>
                    <DateInput value={form.data.valid_until} onChange={(e) => form.setData("valid_until", e.target.value)} />
                    {items.map((item, idx) => (
                        <div key={idx} className="flex gap-2">
                            <Select value={item.product_id} onChange={(e) => setItems(items.map((it, i) => i === idx ? { ...it, product_id: e.target.value } : it))}>
                                <option value="">{t("quotations.product")}</option>
                                {products.map((p) => <option key={p.id} value={p.id}>{p.title} — {money(p.sell_price)}</option>)}
                            </Select>
                            <Input type="number" min="1" value={item.qty} className="w-20"
                                onChange={(e) => setItems(items.map((it, i) => i === idx ? { ...it, qty: Number(e.target.value) } : it))} />
                        </div>
                    ))}
                    <Button type="button" variant="ghost" onClick={() => setItems([...items, { product_id: "", qty: 1 }])}>
                        {t("quotations.addItem")}
                    </Button>
                    <Input placeholder={t("quotations.note")} value={form.data.note} onChange={(e) => form.setData("note", e.target.value)} />
                    <Button type="submit" disabled={form.processing} className="w-full">{t("quotations.create")}</Button>
                </form>
                <div className="lg:col-span-2 space-y-3">
                    <Input placeholder={t("quotations.search")} value={search}
                        onChange={(e) => { setSearch(e.target.value); router.get(route("quotations.index"), { search: e.target.value }, { preserveState: true, replace: true }); }} />
                    <Table>
                        <thead><tr>
                            <th>{t("quotations.folio")}</th><th>{t("quotations.customer")}</th>
                            <th>{t("quotations.validUntil")}</th><th>{t("quotations.status")}</th>
                            <th>{t("quotations.total")}</th><th>{t("quotations.actions")}</th>
                        </tr></thead>
                        <tbody>
                            {quotations.data.map((q) => (
                                <tr key={q.id}>
                                    <td>{q.folio}</td>
                                    <td>{q.customer?.name || "Venta a Público"}</td>
                                    <td>{q.valid_until?.slice(0, 10) || "—"}</td>
                                    <td>
                                        <Badge>{t(`quotations.statuses.${q.effective_status}`)}</Badge>
                                        {q.status !== "convertida" && (
                                            <Select value={q.status} className="ml-2"
                                                onChange={(e) => router.patch(route("quotations.status", q.id), { status: e.target.value }, { preserveScroll: true })}>
                                                {["borrador", "enviada", "aceptada", "vencida"].map((s) => (
                                                    <option key={s} value={s}>{t(`quotations.statuses.${s}`)}</option>
                                                ))}
                                            </Select>
                                        )}
                                    </td>
                                    <td>{money(q.total)}</td>
                                    <td className="space-x-2">
                                        <a href={route("quotations.pdf", q.id)} className="underline">{t("quotations.pdf")}</a>
                                        {q.status !== "convertida" && (
                                            <Button type="button" onClick={() => router.post(route("quotations.convert", q.id))}>
                                                {t("quotations.convert")}
                                            </Button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                            {quotations.data.length === 0 && (
                                <tr><td colSpan={6}>{t("quotations.empty")}</td></tr>
                            )}
                        </tbody>
                    </Table>
                    <Pagination links={quotations.links} />
                </div>
            </div>
        </DashboardLayout>
    );
}
