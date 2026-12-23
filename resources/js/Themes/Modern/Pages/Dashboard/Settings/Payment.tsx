import { useEffect } from 'react';
import Checkbox from "@/Themes/Modern/Components/UI/Checkbox";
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
    cash_enabled: boolean;
    card_enabled: boolean;
    card_terminal_provider?: string | null;
    card_terminal_id?: string | null;
    card_commission_rate?: number | null;
    bank_transfer_enabled: boolean;
    bank_transfer_bank?: string | null;
    bank_transfer_clabe?: string | null;
    bank_transfer_holder?: string | null;
    mercado_pago_enabled: boolean;
    mercado_pago_public_key?: string | null;
    mercado_pago_access_token_configured?: boolean;
    mercado_pago_access_token_masked?: string | null;
    mercado_pago_mode?: string;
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
        cash_enabled: setting?.cash_enabled ?? true,
        card_enabled: setting?.card_enabled ?? true,
        card_terminal_provider: setting?.card_terminal_provider ?? '',
        card_terminal_id: setting?.card_terminal_id ?? '',
        card_commission_rate: setting?.card_commission_rate ?? '',
        bank_transfer_enabled: setting?.bank_transfer_enabled ?? false,
        bank_transfer_bank: setting?.bank_transfer_bank ?? '',
        bank_transfer_clabe: setting?.bank_transfer_clabe ?? '',
        bank_transfer_holder: setting?.bank_transfer_holder ?? '',
        mercado_pago_enabled: setting?.mercado_pago_enabled ?? true,
        mercado_pago_public_key: setting?.mercado_pago_public_key ?? '',
        mercado_pago_access_token: '',
        mercado_pago_clear_access_token: false,
        mercado_pago_mode: setting?.mercado_pago_mode ?? 'test',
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
        ({
            cash: data.cash_enabled,
            card: data.card_enabled,
            bank_transfer: data.bank_transfer_enabled,
            mercado_pago: data.mercado_pago_enabled,
        })[gateway] ?? false;
    const dis = !canUpdatePaymentSettings;
    const hCls = 'text-sm font-semibold text-[var(--m-text)]';
    const hintCls = 'mb-4 text-sm text-[var(--m-muted)]';
    const toggle = (key) => (
        <Switch checked={data[key]} onChange={(event) => setData(key, event.target.checked)} disabled={dis}
            label={data[key] ? t('common.labels.active') : t('common.labels.inactive')} />
    );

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


                    <p className="text-sm text-[var(--m-muted)]">{t('settings.payment.methodsHint')}</p>
                    <Card bodyClassName="p-6">
                        <div className="mb-2 flex items-center justify-between">
                            <h3 className={hCls}>💵 {t('settings.payment.cashTitle')}</h3>{toggle('cash_enabled')}
                        </div>
                        <p className={hintCls}>{t('settings.payment.cashHint')}</p>
                        {errors?.cash_enabled && <p className="text-sm text-[var(--m-danger)]">{errors.cash_enabled}</p>}
                    </Card>
                    <Card bodyClassName="p-6">
                        <div className="mb-2 flex items-center justify-between">
                            <h3 className={hCls}>💳 {t('settings.payment.cardTitle')}</h3>{toggle('card_enabled')}
                        </div>
                        <p className={hintCls}>{t('settings.payment.cardHint')}</p>
                        <div className="grid gap-4 sm:grid-cols-3">
                            <Field label={t('settings.payment.terminalProvider')} error={errors?.card_terminal_provider}>
                                <Input value={data.card_terminal_provider} disabled={dis} placeholder={t('settings.payment.terminalProviderPlaceholder')}
                                    onChange={(event) => setData('card_terminal_provider', event.target.value)} />
                            </Field>
                            <Field label={t('settings.payment.terminalId')} error={errors?.card_terminal_id}>
                                <Input value={data.card_terminal_id} disabled={dis}
                                    onChange={(event) => setData('card_terminal_id', event.target.value)} />
                            </Field>
                            <Field label={t('settings.payment.cardCommission')} error={errors?.card_commission_rate}>
                                <Input type="number" min="0" max="100" step="0.01" value={data.card_commission_rate} disabled={dis}
                                    onChange={(event) => setData('card_commission_rate', event.target.value)} />
                            </Field>
                        </div>
                        <p className="mt-2 text-xs text-[var(--m-muted)]">{t('settings.payment.cardCommissionHint')}</p>
                    </Card>
                    <Card bodyClassName="p-6">
                        <div className="mb-2 flex items-center justify-between">
                            <h3 className={hCls}>🛒 {t('settings.payment.mercadoPagoTitle')}</h3>{toggle('mercado_pago_enabled')}
                        </div>
                        <p className={hintCls}>{t('settings.payment.mercadoPagoHint')}</p>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field label={t('settings.payment.publicKey')} error={errors?.mercado_pago_public_key}>
                                <Input value={data.mercado_pago_public_key} disabled={dis} placeholder="APP_USR-..."
                                    onChange={(event) => setData('mercado_pago_public_key', event.target.value)} />
                            </Field>
                            <Field label={t('settings.payment.mode')} error={errors?.mercado_pago_mode}>
                                <Select value={data.mercado_pago_mode} disabled={dis} className="h-11"
                                    onChange={(event) => setData('mercado_pago_mode', event.target.value)}>
                                    <option value="test">{t('settings.payment.modeTest')}</option>
                                    <option value="production">{t('settings.payment.modeProduction')}</option>
                                </Select>
                            </Field>
                            <Field label={t('settings.payment.accessToken')} error={errors?.mercado_pago_access_token}>
                                <Input type="password" autoComplete="new-password" value={data.mercado_pago_access_token} disabled={dis}
                                    placeholder={setting?.mercado_pago_access_token_masked ?? 'APP_USR-...'}
                                    onChange={(event) => setData('mercado_pago_access_token', event.target.value)} />
                            </Field>
                        </div>
                        <p className="mt-2 text-xs text-[var(--m-muted)]">{t('settings.payment.accessTokenHint')}</p>
                        {setting?.mercado_pago_access_token_configured && (
                            <label className="mt-3 flex items-center gap-2 text-sm text-[var(--m-text)]">
                                <Checkbox checked={data.mercado_pago_clear_access_token} disabled={dis}
                                    onChange={(event) => setData('mercado_pago_clear_access_token', event.target.checked)} />
                                {t('settings.payment.clearAccessToken')}
                            </label>
                        )}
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
                        <div className="mb-4 grid gap-4 sm:grid-cols-3">
                            <Field label={t('settings.payment.transferBank')} error={errors?.bank_transfer_bank}>
                                <Input value={data.bank_transfer_bank} disabled={dis} placeholder={t('settings.payment.transferBankPlaceholder')}
                                    onChange={(event) => setData('bank_transfer_bank', event.target.value)} />
                            </Field>
                            <Field label={t('settings.payment.clabe')} error={errors?.bank_transfer_clabe}>
                                <Input inputMode="numeric" maxLength={18} value={data.bank_transfer_clabe} disabled={dis}
                                    onChange={(event) => setData('bank_transfer_clabe', event.target.value.replace(/\D/g, ''))} />
                            </Field>
                            <Field label={t('settings.payment.holder')} error={errors?.bank_transfer_holder}>
                                <Input value={data.bank_transfer_holder} disabled={dis}
                                    onChange={(event) => setData('bank_transfer_holder', event.target.value)} />
                            </Field>
                        </div>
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
