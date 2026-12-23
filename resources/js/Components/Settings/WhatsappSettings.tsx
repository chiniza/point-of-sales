import { Head, router, useForm } from "@inertiajs/react";
import ConfirmDialog from "@/Components/UI/ConfirmDialog";
import { useEffect, useState } from "react";
import toast from "react-hot-toast";
import Button from "@/Components/UI/Button";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import PageHeader from "@/Components/UI/PageHeader";
import Switch from "@/Components/UI/Switch";
import { get, post as httpPost } from "@/Services/http";
import { IconAlertTriangle, IconPlugConnected, IconPlugConnectedX } from "@tabler/icons-react";
import { useTranslation } from "react-i18next";

/**
 * WhatsApp por sucursal: cada sucursal vincula su propio número/sesión.
 * La librería (whatsapp-web.js) es NO oficial; se avisa en pantalla.
 */
export default function WhatsappSettings({ outlets = [], selectedOutletId = null, settings, waStatus, globalAccount = null }) {
    const { t } = useTranslation();
    const selectedOutlet = outlets.find((o) => o.id === selectedOutletId) || null;

    const { data, setData, post, processing, errors } = useForm({
        outlet_id: selectedOutletId,
        wa_service_url: settings.wa_service_url || "",
        wa_phone: settings.wa_phone || "",
        wa_enabled: settings.wa_enabled || false,
        wa_auto_reminder: settings.wa_auto_reminder || false,
        wa_auto_invoice: settings.wa_auto_invoice || false,
        wa_auto_quotation: settings.wa_auto_quotation || false,
    });

    const [status, setStatus] = useState(waStatus || { connected: false, phone: null, qr: null, starting: false });
    const [polling, setPolling] = useState(false);
    const [testNumber, setTestNumber] = useState("");
    const [confirmDisconnect, setConfirmDisconnect] = useState(false);

    useEffect(() => {
        if (!polling && !status.starting) return;
        const interval = setInterval(fetchStatus, 3000);
        return () => clearInterval(interval);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [polling, status.starting, selectedOutletId]);

    const fetchStatus = async () => {
        try {
            const res = await get(route("settings.whatsapp.status"), {
                params: { outlet_id: selectedOutletId },
            });
            setStatus(res.data);
            if (res.data.connected || res.data.error) setPolling(false);
        } catch {
            return;
        }
    };

    const handleConnect = async () => {
        try {
            const res = await httpPost(route("settings.whatsapp.start"), { outlet_id: selectedOutletId });
            // El gateway puede responder 401/503/caído: Laravel lo traduce a
            // res.data.error en español; no fingir "conectando".
            if (res.data?.status === false || res.data?.error) {
                setStatus((s) => ({ ...s, starting: false, error: res.data?.error || null }));
                toast.error(res.data?.error || t("settings.whatsapp.connectFailed"));
                return;
            }
            setPolling(true);
            setStatus((s) => ({ ...s, starting: true, error: null }));
        } catch {
            toast.error(t("settings.whatsapp.connectFailed"));
        }
    };

    const handleDisconnect = async () => {
        setConfirmDisconnect(false);
        try {
            await httpPost(route("settings.whatsapp.disconnect"), { outlet_id: selectedOutletId });
            setStatus({ connected: false, phone: null, qr: null, starting: false, error: null });
            setPolling(false);
            toast.success(t("settings.whatsapp.disconnected"));
        } catch {
            toast.error(t("settings.whatsapp.disconnectFailed"));
        }
    };

    const handleSave = (e) => {
        e.preventDefault();
        post(route("settings.whatsapp.update"), {
            preserveScroll: true,
            onSuccess: () => toast.success(t("settings.whatsapp.saved")),
            onError: () => toast.error(t("common.messages.saveFailed")),
        });
    };

    const handleTest = async () => {
        if (!testNumber) return toast.error(t("settings.whatsapp.enterTarget"));
        try {
            const res = await httpPost(route("settings.whatsapp.test"), {
                target: testNumber,
                outlet_id: selectedOutletId,
            });
            if (res.data?.status) toast.success(t("settings.whatsapp.testSent"));
            else toast.error(t("settings.whatsapp.sendFailed"));
        } catch {
            toast.error(t("settings.whatsapp.sendFailed"));
        }
    };

    const last10 = (value) => String(value || "").replace(/\D/g, "").slice(-10);
    const phoneMismatch =
        status.connected && data.wa_phone && status.phone && last10(data.wa_phone) !== last10(status.phone);

    return (
        <>
            <Head title={t("settings.whatsapp.title")} />
            <div className="space-y-6">
                <PageHeader
                    title={t("settings.whatsapp.gatewayTitle")}
                    description={t("settings.whatsapp.description")}
                />

                <div className="flex gap-3 rounded-xl border border-warning-300 bg-warning-50 p-4 text-sm text-warning-900 dark:border-warning-800 dark:bg-warning-950/40 dark:text-warning-200 max-w-3xl">
                    <IconAlertTriangle size={20} className="shrink-0 mt-0.5" />
                    <p>{t("settings.whatsapp.unofficialWarning")}</p>
                </div>

                {/* Selector de sucursal */}
                {outlets.length > 0 ? (
                    <div className="max-w-3xl">
                        <p className="text-sm font-semibold text-slate-700 dark:text-slate-300">{t("settings.whatsapp.branchLabel")}</p>
                        <p className="text-xs text-slate-500 mb-3">{t("settings.whatsapp.branchHint")}</p>
                        <div className="grid gap-3 sm:grid-cols-2">
                            {outlets.map((outlet) => {
                                const wa = outlet.whatsapp || {};
                                const selected = outlet.id === selectedOutletId;
                                return (
                                    <Button variant="ghost" size="none"
                                        key={outlet.id}
                                        type="button"
                                        onClick={() =>
                                            router.get(route("settings.whatsapp"), { outlet_id: outlet.id }, { preserveScroll: true })
                                        }
                                        className={`h-auto w-full flex-col items-stretch justify-start text-left rounded-xl border p-4 transition ${
                                            selected
                                                ? "border-primary-500 ring-2 ring-primary-200 dark:ring-primary-900 bg-white dark:bg-slate-900"
                                                : "border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 hover:border-slate-300"
                                        }`}
                                    >
                                        <span className="flex items-center justify-between gap-2">
                                            <span className="font-semibold text-slate-800 dark:text-white">
                                                {outlet.name} <span className="text-xs font-normal text-slate-400">({outlet.code})</span>
                                            </span>
                                            <span
                                                className={`text-xs font-medium px-2 py-0.5 rounded-full ${
                                                    wa.enabled
                                                        ? "bg-success-50 text-success-700 dark:bg-success-900/30 dark:text-success-400"
                                                        : "bg-slate-100 text-slate-500 dark:bg-slate-800"
                                                }`}
                                            >
                                                {wa.configured
                                                    ? wa.enabled
                                                        ? t("settings.whatsapp.enabledShort")
                                                        : t("settings.whatsapp.disabledShort")
                                                    : t("settings.whatsapp.notConfigured")}
                                            </span>
                                        </span>
                                        <span className="mt-1 block text-xs text-slate-500">
                                            {wa.phone || outlet.phone || "—"} · {t("settings.whatsapp.sessionLabel")}: {wa.session_id || `outlet-${outlet.id}`}
                                        </span>
                                    </Button>
                                );
                            })}
                        </div>
                        {globalAccount?.configured && (
                            <p className="mt-3 text-xs text-slate-500">
                                {t("settings.whatsapp.globalAccount")}: {t("settings.whatsapp.globalAccountNote")}
                            </p>
                        )}
                    </div>
                ) : (
                    <p className="text-sm text-slate-500">{t("settings.whatsapp.noBranches")}</p>
                )}

                {/* Estado de la sucursal elegida */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6 max-w-lg">
                    <p className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-3">
                        {selectedOutlet ? `${selectedOutlet.name} (${selectedOutlet.code})` : t("settings.whatsapp.globalAccount")}
                    </p>
                    <div className="flex items-center gap-3 mb-4">
                        <div className={`w-3 h-3 rounded-full ${status.connected ? "bg-success-500" : status.starting ? "bg-warning-400 animate-pulse" : "bg-slate-300"}`} />
                        <span className="font-medium text-slate-800 dark:text-white">
                            {status.connected
                                ? `${t("settings.whatsapp.connectedLabel")} (${status.phone})`
                                : status.starting
                                    ? t("settings.whatsapp.status.connecting")
                                    : t("settings.whatsapp.status.disconnected")}
                        </span>
                    </div>

                    {!status.connected && status.error && (
                        <div className="mb-4 flex gap-2 rounded-lg border border-danger-300 bg-danger-50 p-3 text-sm text-danger-800 dark:border-danger-800 dark:bg-danger-950/40 dark:text-danger-200">
                            <IconAlertTriangle size={18} className="shrink-0 mt-0.5" />
                            <p>
                                <span className="font-semibold">{t("settings.whatsapp.gatewayError")}: </span>
                                {status.error}
                            </p>
                        </div>
                    )}

                    {phoneMismatch && (
                        <p className="mb-4 text-sm text-warning-700 dark:text-warning-300">
                            {t("settings.whatsapp.connectedPhoneMismatch", {
                                connected: status.phone,
                                configured: data.wa_phone,
                            })}
                        </p>
                    )}

                    {status.qr && !status.connected && (
                        <div className="mb-4 text-center">
                            <img src={status.qr} alt={t("settings.whatsapp.qrCode")} className="mx-auto w-48 h-48" />
                            <p className="text-xs text-slate-400 mt-2">{t("settings.whatsapp.scanInstructions")}</p>
                        </div>
                    )}

                    {!status.connected && (
                        <Button onClick={handleConnect} disabled={processing || status.starting}>
                            <IconPlugConnected size={18} />
                            {status.starting ? t("settings.whatsapp.status.connecting") : t("settings.whatsapp.connectWhatsApp")}
                        </Button>
                    )}
                    {status.connected && (
                        <Button variant="danger" onClick={() => setConfirmDisconnect(true)} disabled={processing}>
                            <IconPlugConnectedX size={18} />
                            {t("settings.whatsapp.disconnectConnection")}
                        </Button>
                    )}
                </div>

                {/* Configuración de la sucursal elegida */}
                <form onSubmit={handleSave} className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6 space-y-6 max-w-lg">
                    <Field
                        label={t("settings.whatsapp.phoneLabel")}
                        hint={t("settings.whatsapp.phoneHint")}
                        error={errors.wa_phone}
                    >
                        <Input
                            type="tel"
                            value={data.wa_phone}
                            onChange={(e) => setData("wa_phone", e.target.value)}
                            className="h-11"
                            placeholder={t("settings.whatsapp.phonePlaceholder")}
                        />
                    </Field>

                    <Field
                        label={t("settings.whatsapp.serviceUrlLabel")}
                        hint={t("settings.whatsapp.serviceUrlHint")}
                        error={errors.wa_service_url}
                    >
                        <Input
                            type="text"
                            value={data.wa_service_url}
                            onChange={(e) => setData("wa_service_url", e.target.value)}
                            className="h-11"
                            placeholder={settings.wa_inherited_service_url || t("settings.whatsapp.urlPlaceholder")}
                        />
                    </Field>

                    <Switch
                        checked={data.wa_enabled}
                        onChange={(e) => setData("wa_enabled", e.target.checked)}
                        label={t("settings.whatsapp.enableGateway")}
                    />

                    <div className="border-t border-slate-100 dark:border-slate-800 pt-4">
                        <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-3">{t("settings.whatsapp.autoSend")}</h3>
                        <div className="space-y-2">
                            <Switch
                                checked={data.wa_auto_invoice}
                                onChange={(e) => setData("wa_auto_invoice", e.target.checked)}
                                label={t("settings.whatsapp.invoiceDescription")}
                            />
                            <Switch
                                checked={data.wa_auto_quotation}
                                onChange={(e) => setData("wa_auto_quotation", e.target.checked)}
                                label={t("settings.whatsapp.quotationDescription")}
                            />
                            <Switch
                                checked={data.wa_auto_reminder}
                                onChange={(e) => setData("wa_auto_reminder", e.target.checked)}
                                label={t("settings.whatsapp.reminderDescription")}
                            />
                        </div>
                    </div>

                    <div className="flex justify-end pt-4 border-t border-slate-100 dark:border-slate-800">
                        <Button type="submit" disabled={processing} loading={processing}>
                            {t("settings.whatsapp.saveSettings")}
                        </Button>
                    </div>
                </form>

                {status.connected && (
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6 max-w-lg">
                        <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-3">{t("settings.whatsapp.testSend")}</h3>
                        <div className="flex items-end gap-2">
                            <Field label={t("settings.whatsapp.targetNumber")} className="flex-1">
                                <Input
                                    type="tel"
                                    value={testNumber}
                                    onChange={(e) => setTestNumber(e.target.value)}
                                    placeholder={t("settings.whatsapp.targetPlaceholder")}
                                    className="h-11"
                                />
                            </Field>
                            <Button onClick={handleTest} disabled={processing}>
                                {t("common.buttons.send")}
                            </Button>
                        </div>
                    </div>
                )}
            </div>
            <ConfirmDialog
                open={confirmDisconnect}
                onClose={() => setConfirmDisconnect(false)}
                onConfirm={handleDisconnect}
                description={t("settings.whatsapp.disconnectWarning")}
                confirmLabel={t("settings.whatsapp.disconnectConnection")}
            />
        </>
    );
}
