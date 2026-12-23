import { useEffect, useMemo } from "react";
import { useTranslation } from "react-i18next";
import Field from "@/Components/UI/Field";
import Select from "@/Components/UI/Select";

/**
 * Selector de caja al abrir turno: solo las cajas activas de la
 * sucursal elegida; la ocupada (turno abierto) se muestra deshabilitada.
 * Sin cajas en la sucursal no se pinta nada (apertura legada).
 */
export default function CashRegisterSelect({
    registers = [],
    warehouseId,
    value,
    onChange,
    error,
    className,
}: any) {
    const { t } = useTranslation();

    const options = useMemo(
        () =>
            registers.filter(
                (register: any) =>
                    String(register.warehouse_id) === String(warehouseId)
            ),
        [registers, warehouseId]
    );

    useEffect(() => {
        if (options.length === 0) {
            if (value) onChange("");
            return;
        }
        if (!options.some((register: any) => String(register.id) === String(value))) {
            const firstFree = options.find((register: any) => !register.open_shift);
            onChange(firstFree ? String(firstFree.id) : "");
        }
        // Solo al cambiar de sucursal/opciones, no al teclear.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [options]);

    if (options.length === 0) {
        return null;
    }

    return (
        <Field
            className={className}
            label={t("settings.cashRegisters.select")}
            error={error}
        >
            <Select
                value={value}
                onChange={(event) => onChange(event.target.value)}
                className="h-12 w-full"
            >
                <option value="">{t("settings.cashRegisters.selectPlaceholder")}</option>
                {options.map((register: any) => (
                    <option
                        key={register.id}
                        value={register.id}
                        disabled={Boolean(register.open_shift)}
                    >
                        {register.name} ({register.code}) • {register.paper_size}mm
                        {register.open_shift
                            ? ` • ${t("settings.cashRegisters.occupied")}${
                                  register.open_shift.user_name
                                      ? `: ${register.open_shift.user_name}`
                                      : ""
                              }`
                            : ""}
                    </option>
                ))}
            </Select>
        </Field>
    );
}
