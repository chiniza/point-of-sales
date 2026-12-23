import { Head } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import DashboardLayout from "@/Layouts/DashboardLayout";
import PageHeader from "@/Components/UI/PageHeader";
import Button, { IconButton } from "@/Components/UI/Button";
import ConfirmDialog from "@/Components/UI/ConfirmDialog";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import Select from "@/Components/UI/Select";
import { useAuthorization } from "@/Utils/authorization";
import useCashRegisters from "@/Components/Settings/useCashRegisters";
import {
    IconCashRegister,
    IconPencil,
    IconPlus,
    IconPower,
    IconTrash,
} from "@tabler/icons-react";

/**
 * Configuración → Cajas: varias cajas por sucursal, cada una con su
 * papel 58/80, impresora y serie de venta propia.
 */
export default function CashRegisters({ registers = [], warehouses = [] }: any) {
    const { t } = useTranslation();
    const { can } = useAuthorization();
    const canUpdate = can("store-settings-update");
    const {
        showForm, editing, confirming, setConfirming, form, setField, errors,
        openCreate, openEdit, resetForm, submit, toggle, destroy,
    } = useCashRegisters(warehouses);

    return (
        <>
            <Head title={t("settings.cashRegisters.title")} />
            <PageHeader
                className="mb-6"
                title={t("settings.cashRegisters.title")}
                description={t("settings.cashRegisters.subtitle")}
            />

            <div className="max-w-5xl space-y-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden">
                    <div className="p-4 border-b border-slate-200 dark:border-slate-800 flex items-center justify-between">
                        <h3 className="font-semibold text-slate-800 dark:text-white">
                            {t("settings.cashRegisters.title")} ({registers.length})
                        </h3>
                        {canUpdate && (
                            <Button size="sm" onClick={openCreate}>
                                <IconPlus size={18} />
                                {t("settings.cashRegisters.add")}
                            </Button>
                        )}
                    </div>

                    {registers.length > 0 ? (
                        <div className="divide-y divide-slate-200 dark:divide-slate-800">
                            {registers.map((register: any) => (
                                <div key={register.id} className="p-4 flex items-center gap-4">
                                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                                        <IconCashRegister size={22} className="text-slate-500" />
                                    </div>
                                    <div className="flex-1 min-w-0">
                                        <div className="flex items-center gap-2 flex-wrap">
                                            <p className="font-semibold text-slate-800 dark:text-white truncate">
                                                {register.name}
                                            </p>
                                            <span className="px-2 py-0.5 rounded-lg text-xs font-medium bg-accent-100 text-accent-700 dark:bg-accent-900/30 dark:text-accent-400">
                                                {register.code}
                                            </span>
                                            <span className={`px-2 py-0.5 rounded-lg text-xs font-medium ${register.is_active
                                                ? "bg-success-100 text-success-700 dark:bg-success-900/30 dark:text-success-400"
                                                : "bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400"}`}>
                                                {register.is_active
                                                    ? t("settings.cashRegisters.active")
                                                    : t("settings.cashRegisters.inactive")}
                                            </span>
                                            {register.open_shift && (
                                                <span className="px-2 py-0.5 rounded-lg text-xs font-medium bg-warning-100 text-warning-700 dark:bg-warning-900/30 dark:text-warning-400">
                                                    {t("settings.cashRegisters.openShiftBy", {
                                                        name: register.open_shift.user_name || "",
                                                    })}
                                                </span>
                                            )}
                                        </div>
                                        <p className="text-sm text-slate-500 dark:text-slate-400">
                                            {register.outlet_name || register.warehouse_name}
                                            {" • "}{register.paper_size}mm
                                            {register.printer_name ? ` • ${register.printer_name}` : ""}
                                            {" • "}{t("settings.cashRegisters.nextFolio")}:{" "}
                                            <span className="font-mono">{register.series?.next_folio}</span>
                                        </p>
                                    </div>
                                    {canUpdate && (
                                        <div className="flex items-center gap-2 shrink-0">
                                            <IconButton
                                                label={register.is_active
                                                    ? t("settings.cashRegisters.deactivate")
                                                    : t("settings.cashRegisters.activate")}
                                                variant="ghost"
                                                onClick={() => toggle(register)}
                                            >
                                                <IconPower size={18} />
                                            </IconButton>
                                            <IconButton
                                                label={t("common.a11y.editName", { name: register.name })}
                                                variant="ghost"
                                                onClick={() => openEdit(register)}
                                            >
                                                <IconPencil size={18} />
                                            </IconButton>
                                            <IconButton
                                                label={t("common.a11y.deleteName", { name: register.name })}
                                                variant="ghost"
                                                onClick={() => setConfirming(register)}
                                                className="text-danger-500 hover:bg-danger-50 dark:hover:bg-danger-900/20"
                                            >
                                                <IconTrash size={18} />
                                            </IconButton>
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    ) : (
                        <div className="p-8 text-center">
                            <IconCashRegister size={48} className="mx-auto text-slate-300 dark:text-slate-600 mb-3" />
                            <p className="text-slate-500 dark:text-slate-400">
                                {t("settings.cashRegisters.empty")}
                            </p>
                        </div>
                    )}
                </div>

                {showForm && canUpdate && (
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4 space-y-4">
                        <h3 className="font-semibold text-slate-800 dark:text-white">
                            {editing
                                ? t("settings.cashRegisters.edit")
                                : t("settings.cashRegisters.add")}
                        </h3>
                        <form onSubmit={submit} className="space-y-4">
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                                <Field label={t("settings.cashRegisters.branch")} error={errors.warehouse_id}>
                                    <Select
                                        value={form.warehouse_id}
                                        onChange={(e) => setField("warehouse_id", e.target.value)}
                                    >
                                        {warehouses.map((warehouse: any) => (
                                            <option key={warehouse.id} value={warehouse.id}>
                                                {warehouse.outlet_name || warehouse.name}
                                            </option>
                                        ))}
                                    </Select>
                                </Field>
                                <Field label={t("settings.cashRegisters.name")} error={errors.name}>
                                    <Input
                                        placeholder="Caja 2"
                                        value={form.name}
                                        onChange={(e) => setField("name", e.target.value)}
                                    />
                                </Field>
                                <Field
                                    label={t("settings.cashRegisters.code")}
                                    error={errors.code}
                                    hint={t("settings.cashRegisters.codeHint")}
                                >
                                    <Input
                                        placeholder="C2"
                                        value={form.code}
                                        onChange={(e) => setField("code", e.target.value.toUpperCase())}
                                    />
                                </Field>
                                <Field label={t("settings.cashRegisters.paperSize")} error={errors.paper_size}>
                                    <Select
                                        value={form.paper_size}
                                        onChange={(e) => setField("paper_size", e.target.value)}
                                    >
                                        <option value="58">58mm</option>
                                        <option value="80">80mm</option>
                                    </Select>
                                </Field>
                                <Field label={t("settings.cashRegisters.printerName")} error={errors.printer_name}>
                                    <Input
                                        value={form.printer_name}
                                        onChange={(e) => setField("printer_name", e.target.value)}
                                    />
                                </Field>
                                <Field label={t("settings.cashRegisters.printerMode")} error={errors.printer_mode}>
                                    <Select
                                        value={form.printer_mode}
                                        onChange={(e) => setField("printer_mode", e.target.value)}
                                    >
                                        <option value="">{t("settings.cashRegisters.printerModeNone")}</option>
                                        <option value="usb">USB</option>
                                        <option value="network">{t("settings.printer.modeNetwork")}</option>
                                    </Select>
                                </Field>
                                {form.printer_mode === "network" && (
                                    <>
                                        <Field label={t("settings.cashRegisters.printerHost")} error={errors.printer_host}>
                                            <Input
                                                value={form.printer_host}
                                                onChange={(e) => setField("printer_host", e.target.value)}
                                            />
                                        </Field>
                                        <Field label={t("settings.cashRegisters.printerPort")} error={errors.printer_port}>
                                            <Input
                                                type="number"
                                                min="1"
                                                max="65535"
                                                placeholder="9100"
                                                value={form.printer_port}
                                                onChange={(e) => setField("printer_port", e.target.value)}
                                            />
                                        </Field>
                                    </>
                                )}
                                <Field label={t("settings.cashRegisters.seriesPrefix")} error={errors.series_prefix}>
                                    <Input
                                        placeholder="TRX-C2-"
                                        value={form.series_prefix}
                                        onChange={(e) => setField("series_prefix", e.target.value.toUpperCase())}
                                    />
                                </Field>
                                <Field label={t("settings.cashRegisters.seriesNext")} error={errors.series_next_number}>
                                    <Input
                                        type="number"
                                        min="1"
                                        value={form.series_next_number}
                                        onChange={(e) => setField("series_next_number", e.target.value)}
                                    />
                                </Field>
                                <Field label={t("settings.cashRegisters.active")}>
                                    <Select
                                        value={form.is_active ? "1" : "0"}
                                        onChange={(e) => setField("is_active", e.target.value === "1")}
                                    >
                                        <option value="1">{t("settings.cashRegisters.active")}</option>
                                        <option value="0">{t("settings.cashRegisters.inactive")}</option>
                                    </Select>
                                </Field>
                            </div>
                            <div className="flex items-center gap-3">
                                <Button type="submit">{t("common.buttons.save")}</Button>
                                <Button variant="secondary" onClick={resetForm}>
                                    {t("common.buttons.cancel")}
                                </Button>
                            </div>
                        </form>
                    </div>
                )}

                <ConfirmDialog
                    open={Boolean(confirming)}
                    onClose={() => setConfirming(null)}
                    onConfirm={destroy}
                    title={t("settings.cashRegisters.deleteTitle")}
                    description={t("settings.cashRegisters.deleteConfirm", {
                        name: confirming?.name,
                    })}
                />
            </div>
        </>
    );
}

CashRegisters.layout = (page: any) => <DashboardLayout children={page} />;
