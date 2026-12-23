import { useState } from "react";
import Table from "@/Components/UI/Table";
import Select from "@/Components/UI/Select";
import Checkbox from "@/Components/UI/Checkbox";
import { Head, router, useForm } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import PageHeader from "@/Components/UI/PageHeader";
import Button from "@/Components/UI/Button";
import Input from "@/Components/UI/Input";
import { formatCurrency } from "@/Utils/format";
import { useTranslation } from "react-i18next";

type Period = { key: string; start: string; end: string; pay_date: string; label: string; is_current: boolean; is_next_payment: boolean };
type Row = { id: number; name: string; commission_rate: number; sales_count: number; sales_total: number; returns_total: number; commissionable: number; commission: number };
type Seller = { id: number; name: string; commission_rate: number };
type Split = { user_id: number; name?: string; share_percent: number; commission_rate: number; commission: number };
type Sale = { id: number; invoice: string; date: string; grand_total: number; tax_total: number; base: number; returns_total: number; net: number; commission_is_shared?: boolean; price_list?: { id: number; name: string; commission_rate: number | null } | null; splits: Split[] };

export default function Commissions({ rows, sales, sellers, periods, period, summary, selected_seller }: {
    rows: Row[]; sales: Sale[]; sellers: Seller[]; periods: Period[]; period: Period; selected_seller?: number | null;
    summary: { sales_total: number; commissionable: number; commission: number };
}) {
    const { t } = useTranslation();
    const form = useForm({ rates: sellers.map((s) => ({ id: s.id, commission_rate: s.commission_rate })) });
    const [editing, setEditing] = useState<Sale | null>(null);
    const [splits, setSplits] = useState<Split[]>([]);
    const [isShared, setIsShared] = useState(false);
    const current = periods.find((p) => p.is_current);
    const nextPay = periods.find((p) => p.is_next_payment);

    const openEdit = (sale: Sale) => { setEditing(sale); setSplits(sale.splits.map((s) => ({ ...s }))); setIsShared(!!sale.commission_is_shared || sale.splits.length > 1); };
    const saveSale = () => editing && router.post(route("reports.commissions.sale", editing.id),
        { is_shared: isShared, splits: splits.map((s) => ({ user_id: s.user_id, share_percent: s.share_percent, commission_rate: s.commission_rate === "" as any ? null : s.commission_rate })) },
        { onSuccess: () => setEditing(null) });

    return (
        <DashboardLayout>
            <Head title={t("commissions.title")} />
            <PageHeader title={t("commissions.title")} />
            <p className="mb-4 text-sm text-gray-500">{t("commissions.note")}</p>
            <div className="mb-4 grid gap-3 md:grid-cols-3">
                {current && <Button variant="ghost" size="none" className="rounded-xl border p-3 text-left justify-start" onClick={() => router.get(route("reports.commissions.index"), { period: current.key, seller_id: selected_seller || undefined })}>
                    <div className="text-xs uppercase">{t("commissions.current")}</div><div>{current.label}</div>
                    <div className="text-sm">{t("commissions.payDate")}: {current.pay_date}</div></Button>}
                {nextPay && <Button variant="ghost" size="none" className="rounded-xl border p-3 text-left justify-start" onClick={() => router.get(route("reports.commissions.index"), { period: nextPay.key, seller_id: selected_seller || undefined })}>
                    <div className="text-xs uppercase">{t("commissions.nextPayment")}</div><div>{nextPay.label}</div>
                    <div className="text-sm">{t("commissions.payDate")}: {nextPay.pay_date}</div></Button>}
                <label className="rounded-xl border p-3">{t("commissions.previous")}
                    <Select className="mt-1 w-full" value={period.key}
                        onChange={(e) => router.get(route("reports.commissions.index"), { period: e.target.value, seller_id: selected_seller || undefined })}>
                        {periods.map((p) => <option key={p.key} value={p.key}>{p.label} · {t("commissions.payDate")} {p.pay_date}</option>)}
                    </Select></label>
            </div>
            <h2 className="mb-2 font-semibold">{period.label} · {t("commissions.payDate")}: {period.pay_date}</h2>
            <label className="mb-4 block max-w-xs">{t("commissions.seller")}
                <Select className="mt-1 w-full rounded-xl border p-2" value={selected_seller ?? ""}
                    onChange={(e) => router.get(route("reports.commissions.index"), { period: period.key, seller_id: e.target.value || undefined })}>
                    <option value="">{t("commissions.allSellers")}</option>
                    {sellers.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
                </Select></label>
            <div className="overflow-x-auto rounded-xl border">
                <Table className="w-full text-sm"><Table.Thead><Table.Tr className="text-left">
                    <Table.Th className="p-3">{t("commissions.seller")}</Table.Th><Table.Th className="p-3">{t("commissions.rate")}</Table.Th>
                    <Table.Th className="p-3">{t("commissions.salesCount")}</Table.Th><Table.Th className="p-3">{t("commissions.salesTotal")}</Table.Th>
                    <Table.Th className="p-3">{t("commissions.returns")}</Table.Th><Table.Th className="p-3">{t("commissions.commissionable")}</Table.Th>
                    <Table.Th className="p-3">{t("commissions.commission")}</Table.Th></Table.Tr></Table.Thead>
                    <Table.Tbody>{rows.map((r) => <Table.Tr key={r.id} className="border-t">
                        <Table.Td className="p-3">{r.name}</Table.Td><Table.Td className="p-3">{r.commission_rate}%</Table.Td>
                        <Table.Td className="p-3">{r.sales_count}</Table.Td><Table.Td className="p-3">{formatCurrency(r.sales_total)}</Table.Td>
                        <Table.Td className="p-3">{formatCurrency(r.returns_total)}</Table.Td><Table.Td className="p-3">{formatCurrency(r.commissionable)}</Table.Td>
                        <Table.Td className="p-3 font-semibold">{formatCurrency(r.commission)}</Table.Td></Table.Tr>)}
                        {rows.length === 0 && <Table.Tr><Table.Td className="p-3" colSpan={7}>{t("commissions.empty")}</Table.Td></Table.Tr>}
                    </Table.Tbody>
                    <tfoot><Table.Tr className="border-t font-semibold"><Table.Td className="p-3" colSpan={3}></Table.Td>
                        <Table.Td className="p-3">{formatCurrency(summary.sales_total)}</Table.Td><Table.Td className="p-3"></Table.Td>
                        <Table.Td className="p-3">{formatCurrency(summary.commissionable)}</Table.Td>
                        <Table.Td className="p-3">{formatCurrency(summary.commission)}</Table.Td></Table.Tr></tfoot>
                </Table>
            </div>

            <h2 className="mb-2 mt-6 font-semibold">{t("commissions.sales")}</h2>
            <div className="overflow-x-auto rounded-xl border"><Table className="w-full text-sm">
                <Table.Tbody>{sales.map((s) => <Table.Tr key={s.id} className="border-t">
                    <Table.Td className="p-3">{s.date} · {s.invoice}{s.price_list ? ` · ${s.price_list.name}${s.price_list.commission_rate != null ? ` ${s.price_list.commission_rate}%` : ""}` : ""}{s.commission_is_shared ? ` · ${t("commissions.shared")}` : ""}</Table.Td><Table.Td className="p-3">{formatCurrency(s.grand_total)} − IVA {formatCurrency(s.tax_total)} = {formatCurrency(s.net)}</Table.Td>
                    <Table.Td className="p-3">{s.splits.map((x) => `${x.name ?? x.user_id} ${x.share_percent}% @ ${x.commission_rate}% = ${formatCurrency(x.commission)}`).join(" · ")}</Table.Td>
                    <Table.Td className="p-3"><Button onClick={() => openEdit(s)}>{t("commissions.editSale")}</Button></Table.Td></Table.Tr>)}
                </Table.Tbody></Table></div>

            {editing && <div className="mt-4 space-y-2 rounded-xl border p-4">
                <div className="font-semibold">{editing.invoice} · {t("commissions.commissionable")}: {formatCurrency(editing.net)}</div>
                <label className="flex items-center gap-2 text-sm">
                    <Checkbox checked={isShared} onChange={(e) => { setIsShared(e.target.checked); if (!e.target.checked && splits.length > 0) setSplits([{ ...splits[0], share_percent: 100 }]); }} />
                    {t("commissions.shared")} <span className="text-gray-500">{t("commissions.sharedHint")}</span>
                </label>
                {splits.map((s, i) => <div key={i} className="flex flex-wrap items-center gap-2">
                    <Select value={s.user_id} onChange={(e) => { const v = [...splits]; v[i] = { ...v[i], user_id: Number(e.target.value) }; setSplits(v); }}>
                        {sellers.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</Select>
                    <label>{t("commissions.share")} <Input type="number" className="w-24" value={s.share_percent}
                        onChange={(e: any) => { const v = [...splits]; v[i] = { ...v[i], share_percent: e.target.value }; setSplits(v); }} /></label>
                    <label>{t("commissions.rate")} <Input type="number" step="0.01" className="w-24" value={s.commission_rate}
                        onChange={(e: any) => { const v = [...splits]; v[i] = { ...v[i], commission_rate: e.target.value }; setSplits(v); }} /></label>
                    {splits.length > 1 && <Button onClick={() => setSplits(splits.filter((_, j) => j !== i))}>×</Button>}
                </div>)}
                <div className="flex gap-2">
                    {isShared && <Button onClick={() => sellers[0] && setSplits([...splits, { user_id: sellers[0].id, share_percent: 0, commission_rate: sellers[0].commission_rate, commission: 0 }])}>{t("commissions.addSeller")}</Button>}
                    <span className="text-sm">{t("commissions.share")}: {splits.reduce((a, s) => a + (Number(s.share_percent) || 0), 0)}%</span>
                    <Button onClick={saveSale}>{t("commissions.saveSale")}</Button>
                </div>
            </div>}

            <form className="mt-6 space-y-2" onSubmit={(e) => { e.preventDefault(); form.post(route("reports.commissions.rates")); }}>
                {sellers.map((s, i) => <div key={s.id} className="flex items-center gap-3">
                    <span className="w-48">{s.name}</span>
                    <Input type="number" min="0" max="100" step="0.01" className="w-28"
                        value={form.data.rates[i]?.commission_rate ?? 2.5}
                        onChange={(e: any) => { const rates = [...form.data.rates]; rates[i] = { id: s.id, commission_rate: e.target.value }; form.setData("rates", rates); }} />
                    <span>%</span></div>)}
                <Button type="submit" disabled={form.processing}>{t("commissions.saveRates")}</Button>
            </form>
        </DashboardLayout>
    );
}
