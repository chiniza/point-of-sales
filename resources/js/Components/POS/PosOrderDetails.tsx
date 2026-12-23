import Switch from "@/Components/UI/Switch";
import Field from "@/Components/UI/Field";
import DateInput from "@/Components/UI/DateInput";
import Button from "@/Components/UI/Button";
import Label from "@/Components/UI/Label";
import Input from "@/Components/UI/Input";
import Textarea from "@/Components/UI/Textarea";
import { useTranslation } from "react-i18next";
import { router, usePage } from "@inertiajs/react";
import toast from "react-hot-toast";
import { formatCurrency } from "@/Utils/format";

export default function PosOrderDetails({
    payLater,
    setPayLater,
    setSelectedBankAccount,
    setPaymentMethod,
    dueDate,
    setDueDate,
    orderType,
    onOrderTypeChange,
    isDelivery,
    courier,
    setCourier,
    shippingInput,
    setShippingInput,
    discountInput,
    setDiscountInput,
    discountReason = "",
    setDiscountReason = (_v: string) => {},
    discountError = null,
    orderNote,
    setOrderNote,
    selectedCustomer = null,
    delivery = {} as any,
    setDelivery = (_v: any) => {},
    deliveryType = "local",
    setDeliveryType = (_v: any) => {},
}) {
    const { t } = useTranslation();
    const deliveryIntel = (usePage().props as any).features?.delivery_intel !== false;
    const quotationsEnabled = (usePage().props as any).features?.quotations !== false;
    const rentalsEnabled = (usePage().props as any).features?.rentals !== false;
    return (
        <>
            <div className="flex items-center justify-between p-3 rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800">
                <div>
                    <p className="text-sm font-semibold text-slate-800 dark:text-white">
                        {t("transactions.payLaterNota")}
                    </p>
                    <p className="text-xs text-slate-500 dark:text-slate-400">
                        {!selectedCustomer?.id ||
                        selectedCustomer?.rfc === "XAXX010101000"
                            ? t("transactions.creditOnlyRegistered")
                            : t("transactions.payLaterDesc")}
                    </p>
                </div>
                <Switch
                    disabled={
                        !selectedCustomer?.id ||
                        selectedCustomer?.rfc === "XAXX010101000" ||
                        selectedCustomer?.rfc === "XEXX010101000"
                    }
                    checked={payLater}
                    onChange={(e) => {
                        setPayLater(e.target.checked);
                        if (e.target.checked) {
                            setSelectedBankAccount(null);
                            setPaymentMethod("cash");
                        }
                    }}
                />
            </div>

            {quotationsEnabled && <Button
                type="button"
                variant="ghost"
                className="w-full min-h-10 rounded-xl border border-slate-200 dark:border-slate-700 text-sm font-semibold"
                onClick={() =>
                    router.post(
                        route("quotations.from-cart"),
                        {
                            customer_id: selectedCustomer?.id ?? null,
                            discount: Math.max(0, Number(discountInput) || 0),
                            note: orderNote || null,
                        },
                        {
                            preserveScroll: true,
                            onSuccess: (page) =>
                                toast.success(
                                    (page.props as any).flash?.success ||
                                        t("quotations.title")
                                ),
                            onError: (errors) =>
                                toast.error(
                                    (Object.values(errors)[0] as string) ||
                                        t("transactions.saveFailed")
                                ),
                        }
                    )
                }
            >
                {t("transactions.quoteFromPos")}
            </Button>}

            {rentalsEnabled && <Button
                type="button"
                variant="ghost"
                className="w-full min-h-10 rounded-xl border border-slate-200 dark:border-slate-700 text-sm font-semibold"
                onClick={() => router.visit(route("rentals.index"))}
            >
                Rentas de equipo
            </Button>}

            {payLater && (
                <Field label={t("transactions.dueDateLabel")}>
                    <DateInput
                        value={dueDate}
                        onChange={(e) => setDueDate(e.target.value)}
                        className="w-full h-11 px-3 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-sm focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500"
                    />
                </Field>
            )}

            <div className="space-y-3 rounded-xl border border-slate-200 bg-slate-50/70 p-3 dark:border-slate-700 dark:bg-slate-800/40">
                <p className="text-sm font-semibold text-slate-800 dark:text-white">
                    {t("transactions.orderDetails")}
                </p>

                <div>
                    <Label className="mb-2 block text-xs font-medium text-slate-600 dark:text-slate-400">{t("transactions.orderType")}</Label>
                    <div className="grid grid-cols-2 gap-2">
                        {[
                            { value: "in_store", label: t("transactions.orderDineIn") },
                            { value: "delivery", label: t("transactions.orderDelivery") },
                        ].map((type) => (
                            <Button
                                key={type.value}
                                type="button"
                                variant="ghost"
                                onClick={() => onOrderTypeChange(type.value)}
                                className={`min-h-10 !h-auto !rounded-lg px-1 py-2 text-xs font-semibold transition-all ${
                                    orderType === type.value
                                        ? "!bg-primary-500 !text-white"
                                        : "bg-white text-slate-600 hover:bg-slate-100 dark:bg-slate-800 dark:text-slate-400 dark:hover:bg-slate-700"
                                }`}
                            >
                                {type.label}
                            </Button>
                        ))}
                    </div>
                </div>

                {isDelivery && deliveryIntel && (
                    <div className="space-y-2">
                        <div className="grid grid-cols-2 gap-2">
                            {[{value:"local",label:t("transactions.deliveryLocal")},{value:"parcel",label:t("transactions.deliveryParcel")}].map((type)=>(
                                <Button key={type.value} type="button" variant="ghost" onClick={()=>setDeliveryType(type.value)}
                                    className={`min-h-10 !h-auto !rounded-lg px-1 py-2 text-xs font-semibold ${deliveryType===type.value ? "!bg-primary-500 !text-white" : "bg-white text-slate-600 dark:bg-slate-800 dark:text-slate-400"}`}>
                                    {type.label}
                                </Button>
                            ))}
                        </div>
                        {[
                            ["recipient_name", t("transactions.recipientName")],
                            ["recipient_phone", t("transactions.recipientPhone")],
                            ["delivery_street", t("transactions.deliveryStreet")],
                            ["delivery_colonia", t("transactions.deliveryColonia")],
                            ["delivery_municipio", t("transactions.deliveryMunicipio")],
                            ...(deliveryType==="parcel" ? [["delivery_estado", t("transactions.deliveryEstado")],["delivery_cp", t("transactions.deliveryCp")]] : []),
                        ].map(([key,label])=>(
                            <Field key={key} label={label}>
                                <Input value={delivery[key]||""} onChange={(e)=>setDelivery({...delivery,[key]:e.target.value})} onBlur={key==="recipient_phone"?async(e)=>{const phone=e.target.value.trim();if(phone.replace(/\D/g,"").length<10)return;try{const r=await fetch(route("customers.lookup")+"?phone="+encodeURIComponent(phone),{headers:{Accept:"application/json"}});const j=await r.json();if(j.customer){setDelivery((d:any)=>({...d,...(j.customer.delivery||{}),recipient_name:j.customer.name||d.recipient_name,recipient_phone:j.customer.phone_e164||phone}));toast.success(`Cliente recurrente: ${j.customer.name} · ${j.customer.transactions_count} compras`);}}catch{}}:undefined} />
                            </Field>
                        ))}
                        {deliveryType==="parcel" && (<>
                            <Field label={t("transactions.carrierOptional")}>
                                <Input value={courier} onChange={(e)=>setCourier(e.target.value)} placeholder={t("transactions.courierPlaceholder")} />
                            </Field>
                            <Field label={t("transactions.trackingOptional")}>
                                <Input value={delivery.tracking_number||""} onChange={(e)=>setDelivery({...delivery,tracking_number:e.target.value})} />
                            </Field>
                        </>)}
                        <Field label={deliveryType==="local" ? t("transactions.shippingCostLocal") : t("transactions.shippingCostParcel")}>
                            <Input type="text" inputMode="numeric" value={shippingInput}
                                onChange={(e)=>setShippingInput(e.target.value.replace(/[^\d]/g,""))} placeholder="0" />
                        </Field>
                        <p className="text-xs text-slate-500">{deliveryType==="local" ? t("transactions.shippingLocalNote") : t("transactions.shippingParcelNote")}</p>
                    </div>
                )}

                {isDelivery && !deliveryIntel && (
                    <Field label={t("transactions.shippingCost")}>
                        <Input type="text" inputMode="numeric" value={shippingInput} onChange={(e)=>setShippingInput(e.target.value.replace(/[^\d]/g,""))} placeholder="0" />
                    </Field>
                )}
                <div>
                    <div className="relative">
                        <span className="absolute left-3 top-[2.875rem] -translate-y-1/2 text-sm text-slate-400">{t("common.labels.currencySymbol")}</span>
                        <Field label={t("transactions.manualDiscount")}>
                            <Input
                                type="text"
                                inputMode="numeric"
                                value={discountInput}
                                onChange={(e) =>
                                    setDiscountInput(e.target.value.replace(/[^\d]/g, ""))
                                }
                                placeholder="0"
                                className="h-10 w-full rounded-xl border border-slate-200 bg-white pl-10 pr-4 text-sm text-slate-800 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                            />
                        </Field>
                    </div>
                    {(Number(discountInput) || 0) > 0 && (
                        <div className="mt-2 space-y-1">
                            <Field label={t("transactions.discountReason")}>
                                <Input
                                    type="text"
                                    value={discountReason}
                                    onChange={(e) => setDiscountReason(e.target.value)}
                                    maxLength={255}
                                    placeholder={t("transactions.discountReasonPlaceholder")}
                                    className="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm text-slate-800 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                                />
                            </Field>
                            {discountError ? (
                                <p className="text-xs font-medium text-rose-600 dark:text-rose-400">
                                    {t(
                                        discountError === "reason"
                                            ? "transactions.discountReasonRequired"
                                            : discountError === "exceeds"
                                              ? "transactions.discountExceedsSubtotal"
                                              : "transactions.discountZeroTotal"
                                    )}
                                </p>
                            ) : (
                                <p className="text-xs text-slate-500 dark:text-slate-400">
                                    {t("transactions.discountCapHint")}
                                </p>
                            )}
                        </div>
                    )}
                </div>

                <Field label={t("common.labels.note")}>
                    <Textarea
                        value={orderNote}
                        onChange={(e) => setOrderNote(e.target.value)}
                        rows={2}
                        maxLength={1000}
                        placeholder={t("transactions.orderNote")}
                        className="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                    />
                </Field>
            </div>
        </>
    );
}