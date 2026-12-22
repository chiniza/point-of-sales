import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { Head, useForm, usePage } from '@inertiajs/react';
import DashboardLayout from '@/Themes/Modern/Layouts/DashboardLayout';
import PageHeader from '@/Themes/Modern/Components/UI/PageHeader';
import Card from '@/Themes/Modern/Components/UI/Card';
import Button from '@/Themes/Modern/Components/UI/Button';
import Switch from '@/Themes/Modern/Components/UI/Switch';
import Select from '@/Themes/Modern/Components/UI/Select';
import { Field, Input } from '@/Themes/Modern/Components/UI/Field';
import { IconCash, IconCreditCard, IconDeviceFloppy } from '@tabler/icons-react';
import toast from 'react-hot-toast';
import { useAuthorization } from '@/Utils/authorization';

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
    const canUpdatePaymentSettings = can('payment-settings-update');

    const { data, setData, put, errors, processing } = useForm({
        default_gateway: setting?.default_gateway ?? 'cash',
        bank_transfer_enabled: setting?.bank_transfer_enabled ?? false,
    });

    useEffect(() => {
        if (flash?.success) {
            toast.success(flash.success);
        }
        if (flash?.error) {
            toast.error(flash.error);
        }
    }, [flash]);

    const handleSubmit = (event) => {
        event.preventDefault();

        put(route('settings.payments.update'), { preserveScroll: true });
    };

    const isGatewaySelectable = (gateway) =>
        gateway !== 'bank_transfer' || data.bank_transfer_enabled;

    return (
        <>
            <Head title={t('settings.payment.pageTitle')} />

            <div className="max-w-3xl space-y-6">
                <PageHeader
                    title={t('settings.payment.gatewayTitle')}
                    description={t('settings.payment.description')}
                />

                <form onSubmit={handleSubmit} className="space-y-6">
                    <Card bodyClassName="p-6">
                        <h3 className="mb-4 flex items-center gap-2 text-sm font-semibold text-[var(--m-text)]">
                            <IconCash size={18} aria-hidden="true" />
                            {t('settings.payment.defaultGateway')}
                        </h3>
                        <p className="mb-4 text-sm text-[var(--m-muted)]">{t('settings.payment.defaultGatewayHint')}</p>
                        {!canUpdatePaymentSettings && (
                            <div className="mb-4 rounded-xl border border-[var(--m-warning-soft)] bg-[var(--m-warning-soft)] px-4 py-3 text-sm text-[var(--m-warning)]">
                                {t('settings.payment.viewOnlyHint')}
                            </div>
                        )}
                        <Field label={t('settings.payment.selectGateway')} error={errors?.default_gateway}>
                            <Select
                                value={data.default_gateway}
                                onChange={(event) => setData('default_gateway', event.target.value)}
                                disabled={!canUpdatePaymentSettings}
                                className="h-11"
                            >
                                {supportedGateways.map((gateway) => (
                                    <option key={gateway.value} value={gateway.value} disabled={!isGatewaySelectable(gateway.value)}>
                                        {gateway.label}
                                        {!isGatewaySelectable(gateway.value) && ` (${t('settings.payment.inactiveSuffix')})`}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                    </Card>

                    <Card bodyClassName="p-6">
                        <div className="mb-4 flex items-center justify-between">
                            <h3 className="text-sm font-semibold text-[var(--m-text)]">🏦 {t('settings.payment.bankTransferTitle')}</h3>
                            <Switch
                                checked={data.bank_transfer_enabled}
                                onChange={(event) => setData('bank_transfer_enabled', event.target.checked)}
                                disabled={!canUpdatePaymentSettings}
                                label={data.bank_transfer_enabled ? t('common.labels.active') : t('common.labels.inactive')}
                            />
                        </div>
                        <p className="mb-4 text-sm text-[var(--m-muted)]">{t('settings.payment.manualTransferHint')}</p>
                        <a
                            href={route('settings.bank-accounts.index')}
                            className="inline-flex items-center gap-2 text-sm font-medium text-[var(--m-accent)] hover:underline"
                        >
                            {t('settings.payment.manageBankAccounts')}
                        </a>
                    </Card>

                    <div className="flex justify-end">
                        <Button type="submit" disabled={processing || !canUpdatePaymentSettings} loading={processing}>
                            <IconDeviceFloppy size={18} aria-hidden="true" />
                            {processing ? t('common.buttons.saving') : t('settings.genericSaveConfig')}
                        </Button>
                    </div>
                </form>
            </div>
        </>
    );
}

Payment.layout = (page) => <DashboardLayout children={page} />;
