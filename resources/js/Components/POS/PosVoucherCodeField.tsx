import { useState } from "react";
import toast from "react-hot-toast";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import Button from "@/Components/UI/Button";
import { validateVoucherCode } from "@/Services/transactions";
import { formatCurrency } from "@/Utils/format";

/**
 * Canje de cupón por código tecleado/escaneado. El servidor valida
 * dueño, sucursal, vigencia y compra mínima contra el carrito; si
 * aplica se selecciona el cupón y el preview/checkout revalidan.
 */
export default function PosVoucherCodeField({
    selectedCustomer,
    selectedVoucherId,
    setSelectedVoucherId,
}) {
    const [code, setCode] = useState("");
    const [checking, setChecking] = useState(false);
    const [applied, setApplied] = useState(null);

    const apply = async () => {
        const trimmed = code.trim();
        if (!trimmed || checking) return;
        if (!selectedCustomer?.id) {
            toast.error("Selecciona primero al cliente dueño del cupón.");
            return;
        }
        setChecking(true);
        try {
            const response = await validateVoucherCode({
                code: trimmed,
                customer_id: selectedCustomer.id,
            });
            const data = response.data?.data;
            setSelectedVoucherId(String(data.voucher.id));
            setApplied(data);
            toast.success(
                `Cupón ${data.voucher.code} aplicado: -${formatCurrency(data.discount)}`
            );
        } catch (error) {
            setApplied(null);
            toast.error((error as any)?.message || "El cupón no aplica.");
        } finally {
            setChecking(false);
        }
    };

    const clear = () => {
        setCode("");
        setApplied(null);
        setSelectedVoucherId("");
    };

    return (
        <Field label="Cupón (código)">
            <div>
            <div className="flex gap-2">
                <Input
                    value={code}
                    onChange={(e) => setCode(e.target.value.toUpperCase())}
                    onKeyDown={(e) => {
                        if (e.key === "Enter") {
                            e.preventDefault();
                            apply();
                        }
                    }}
                    placeholder="Teclea o escanea el código"
                    className="h-10 flex-1"
                />
                <Button
                    type="button"
                    variant="secondary"
                    disabled={checking || !code.trim()}
                    onClick={apply}
                >
                    {checking ? "Validando…" : "Aplicar"}
                </Button>
                {applied && String(applied.voucher.id) === String(selectedVoucherId) && (
                    <Button type="button" variant="secondary" onClick={clear}>
                        Quitar
                    </Button>
                )}
            </div>
            {applied && String(applied.voucher.id) === String(selectedVoucherId) && (
                <p className="mt-1 text-xs text-success-600">
                    {applied.voucher.code} · {applied.voucher.name} · -
                    {formatCurrency(applied.discount)}
                </p>
            )}
            </div>
        </Field>
    );
}
