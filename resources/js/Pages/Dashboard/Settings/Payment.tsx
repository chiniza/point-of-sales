import { useEffect } from "react";
import { useTranslation } from "react-i18next";
import { Head, useForm, usePage } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Button from "@/Components/UI/Button";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import PageHeader from "@/Components/UI/PageHeader";
import Select from "@/Components/UI/Select";
import Switch from "@/Components/UI/Switch";
import { useAuthorization } from "@/Utils/authorization";
import {
    IconDeviceFloppy,
    IconCash,
} from "@tabler/icons-react";
import toast from "react-hot-toast";

type PaymentSetting = {
    default_gateway: string;
    bank_transfer_enabled: boolean;
};

export default function Payment({
    setting,
    supportedGateways = [],
}: {
    setting: PaymentSetting;
    supportedGateways?: { value: string; label: string }[];
}) {
    const { t } = useTranslation();
    const { flash } = usePage().props;
    const { can } = useAuthorization();
    const canUpdatePaymentSettings = can("payment-settings-update");

    const { data, setData, put, errors, processing } = useForm({
        default_gateway: setting?.default_gateway ?? "cash",
        bank_transfer_enabled: setting?.bank_transfer_enabled ?? false,
    });

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    const handleSubmit = (e) => {
        e.preventDefault();
        put(route("settings.payments.update"), { preserveScroll: true });
    };

    const isGatewaySelectable = (gateway) =>
        gateway !== "bank_transfer" || data.bank_transfer_enabled;

    return (
        <>
            <Head title={t("settings.payment.pageTitle")} />

            <PageHeader
                className="mb-6"
                title={t("settings.payment.gatewayTitle")}
                description={t("settings.payment.description")}
            />

            <form onSubmit={handleSubmit} className="max-w-3xl space-y-6">
                {/* Default Gateway */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6">
                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-4 flex items-center gap-2">
                        <IconCash size={18} />{t("settings.payment.defaultGateway")}</h3>
                    <p className="text-sm text-slate-500 dark:text-slate-400 mb-4">{t("settings.payment.defaultGatewayHint")}</p>
                    {!canUpdatePaymentSettings && (
                        <div className="mb-4 rounded-xl border border-warning-200 bg-warning-50 px-4 py-3 text-sm text-warning-800 dark:border-warning-900/60 dark:bg-warning-950/30 dark:text-warning-300">{t("settings.payment.viewOnlyHint")}</div>
                    )}
                    <Field label={t("settings.payment.selectGateway")} error={errors?.default_gateway}>
                        <Select
                            value={data.default_gateway}
                            onChange={(e) =>
                                setData("default_gateway", e.target.value)
                            }
                            disabled={!canUpdatePaymentSettings}
                            className="h-11"
                        >
                            {supportedGateways.map((gw) => (
                                <option
                                    key={gw.value}
                                    value={gw.value}
                                    disabled={!isGatewaySelectable(gw.value)}
                                >
                                    {gw.label}
                                    {!isGatewaySelectable(gw.value) &&
                                        ` (${t("settings.payment.inactiveSuffix")})`}
                                </option>
                            ))}
                        </Select>
                    </Field>
                </div>

                {/* Bank Transfer */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6">
                    <div className="flex items-center justify-between mb-4">
                        <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-300 flex items-center gap-2">
                            🏦 {t("settings.payment.bankTransferTitle")}
                        </h3>
                        <Switch
                            checked={data.bank_transfer_enabled}
                            onChange={(e) =>
                                setData(
                                    "bank_transfer_enabled",
                                    e.target.checked
                                )
                            }
                            disabled={!canUpdatePaymentSettings}
                            label={
                                data.bank_transfer_enabled
                                    ? t("common.labels.active")
                                    : t("common.labels.inactive")
                            }
                        />
                    </div>
                    <p className="text-sm text-slate-500 dark:text-slate-400 mb-4">{t("settings.payment.manualTransferHint")}</p>
                    <a
                        href={route("settings.bank-accounts.index")}
                        className="inline-flex items-center gap-2 text-sm text-primary-500 hover:text-primary-600 font-medium"
                    >{t("settings.payment.manageBankAccounts")}</a>
                </div>
                {/* Submit */}
                <div className="flex justify-end">
                    <Button
                        type="submit"
                        disabled={processing || !canUpdatePaymentSettings}
                        loading={processing}
                    >
                        <IconDeviceFloppy size={18} />
                        {processing ? t("common.buttons.saving") : t("settings.genericSaveConfig")}
                    </Button>
                </div>
            </form>
        </>
    );
}

Payment.layout = (page) => <DashboardLayout children={page} />;
