import DashboardLayout from "@/Themes/Modern/Layouts/DashboardLayout";
import { useTranslation } from "react-i18next";
import { Head, useForm } from "@inertiajs/react";
import Button from "@/Themes/Modern/Components/UI/Button";
import { Input } from "@/Themes/Modern/Components/UI/Field";
import PageHeader from "@/Themes/Modern/Components/UI/PageHeader";
import toast from "react-hot-toast";
import { formatCurrency } from "@/Utils/format";

export default function Target({ sellers = [] }) {
    const { t } = useTranslation();
    const form = useForm({ targets: sellers.map((s) => ({ id: s.id, monthly_sales_target: s.target })) });
    const submit = (e) => { e.preventDefault(); form.post(route("settings.target.update"), {
        preserveScroll: true,
        onSuccess: () => toast.success(t("settings.target.saved")),
        onError: () => toast.error(t("settings.target.saveFailed")),
    }); };
    return (<><Head title={t("settings.target.title")} />
        <div className="space-y-6">
            <PageHeader title={t("settings.target.title")} description={t("settings.target.subtitle")} />
            <form onSubmit={submit} className="space-y-3 rounded-xl border bg-white p-6 dark:bg-slate-900">
                {sellers.map((s, i) => (
                    <div key={s.id} className="flex flex-wrap items-center gap-3 border-b pb-3">
                        <span className="w-48 font-medium">{s.name}</span>
                        <Input type="number" min="0" className="w-40" value={form.data.targets[i]?.monthly_sales_target ?? 0}
                            onChange={(e) => { const targets = [...form.data.targets]; targets[i] = { id: s.id, monthly_sales_target: e.target.value }; form.setData("targets", targets); }} />
                        <span className="text-sm text-slate-500">{t("settings.target.currentProgress")}: {formatCurrency(s.sold)} / {formatCurrency(s.target)} ({s.percent}%)</span>
                    </div>))}
                <Button type="submit" disabled={form.processing}>{t("settings.genericSaveTarget")}</Button>
            </form>
            <p className="text-sm text-slate-500">{t("settings.target.progressHint")}</p>
        </div></>);
}
Target.layout = (page) => <DashboardLayout children={page} />;
