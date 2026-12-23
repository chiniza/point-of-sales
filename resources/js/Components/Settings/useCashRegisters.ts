import { useEffect, useState } from "react";
import { router, usePage } from "@inertiajs/react";
import toast from "react-hot-toast";

export type CashRegisterRow = {
    id: number;
    warehouse_id: number;
    warehouse_name?: string | null;
    warehouse_code?: string | null;
    outlet_id?: number | null;
    outlet_name?: string | null;
    name: string;
    code: string;
    paper_size: number;
    printer_name?: string | null;
    printer_mode?: string | null;
    printer_host?: string | null;
    printer_port?: number | null;
    is_active: boolean;
    sort_order: number;
    open_shift?: { id: number; user_name?: string | null } | null;
    series: { prefix: string; next_number: number; next_folio: string };
};

export type CashRegisterForm = {
    warehouse_id: string;
    name: string;
    code: string;
    paper_size: string;
    printer_name: string;
    printer_mode: string;
    printer_host: string;
    printer_port: string;
    is_active: boolean;
    series_prefix: string;
    series_next_number: string;
};

const emptyForm = (warehouseId = ""): CashRegisterForm => ({
    warehouse_id: warehouseId,
    name: "",
    code: "",
    paper_size: "80",
    printer_name: "",
    printer_mode: "",
    printer_host: "",
    printer_port: "",
    is_active: true,
    series_prefix: "",
    series_next_number: "",
});

/**
 * Estado y acciones del CRUD de cajas, compartido por el tema clásico y
 * Modern (cada uno solo pinta con sus primitivas).
 */
export default function useCashRegisters(warehouses: any[] = []) {
    const { flash } = usePage().props as any;
    const [showForm, setShowForm] = useState(false);
    const [editing, setEditing] = useState<CashRegisterRow | null>(null);
    const [confirming, setConfirming] = useState<CashRegisterRow | null>(null);
    const [form, setForm] = useState<CashRegisterForm>(() =>
        emptyForm(warehouses[0] ? String(warehouses[0].id) : "")
    );
    const [errors, setErrors] = useState<Record<string, string>>({});

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    const setField = (field: keyof CashRegisterForm, value: any) =>
        setForm((current) => ({ ...current, [field]: value }));

    const resetForm = () => {
        setForm(emptyForm(warehouses[0] ? String(warehouses[0].id) : ""));
        setErrors({});
        setEditing(null);
        setShowForm(false);
    };

    const openCreate = () => {
        resetForm();
        setShowForm(true);
    };

    const openEdit = (register: CashRegisterRow) => {
        setEditing(register);
        setErrors({});
        setForm({
            warehouse_id: String(register.warehouse_id),
            name: register.name,
            code: register.code,
            paper_size: String(register.paper_size),
            printer_name: register.printer_name || "",
            printer_mode: register.printer_mode || "",
            printer_host: register.printer_host || "",
            printer_port: register.printer_port ? String(register.printer_port) : "",
            is_active: register.is_active,
            series_prefix: register.series?.prefix || "",
            series_next_number: register.series
                ? String(register.series.next_number)
                : "",
        });
        setShowForm(true);
    };

    const payload = () => ({
        warehouse_id: form.warehouse_id ? Number(form.warehouse_id) : undefined,
        name: form.name,
        code: form.code.toUpperCase(),
        paper_size: Number(form.paper_size),
        printer_name: form.printer_name || null,
        printer_mode: form.printer_mode || null,
        printer_host: form.printer_host || null,
        printer_port: form.printer_port ? Number(form.printer_port) : null,
        is_active: form.is_active,
        series_prefix: form.series_prefix || undefined,
        series_next_number: form.series_next_number
            ? Number(form.series_next_number)
            : undefined,
    });

    const submit = (event?: any) => {
        event?.preventDefault();
        setErrors({});
        const options = {
            preserveScroll: true,
            onError: (err: any) => setErrors(err),
            onSuccess: () => resetForm(),
        };
        if (editing) {
            router.put(route("settings.cash-registers.update", editing.id), payload(), options);
        } else {
            router.post(route("settings.cash-registers.store"), payload(), options);
        }
    };

    const toggle = (register: CashRegisterRow) =>
        router.patch(route("settings.cash-registers.toggle", register.id), {}, {
            preserveScroll: true,
            onError: (err: any) =>
                toast.error(err.is_active || Object.values(err)[0] || "Error"),
        });

    const destroy = () => {
        if (!confirming) return;
        router.delete(route("settings.cash-registers.destroy", confirming.id), {
            preserveScroll: true,
            onSuccess: () => setConfirming(null),
            onError: (err: any) =>
                toast.error(err.cash_register || Object.values(err)[0] || "Error"),
        });
    };

    return {
        showForm,
        setShowForm,
        editing,
        confirming,
        setConfirming,
        form,
        setField,
        errors,
        openCreate,
        openEdit,
        resetForm,
        submit,
        toggle,
        destroy,
    };
}
