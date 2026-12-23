import { useState } from "react";
import { Head, router } from "@inertiajs/react";
import toast from "react-hot-toast";
import DashboardLayout from "@/Layouts/DashboardLayout";
import PageHeader from "@/Components/UI/PageHeader";
import Button from "@/Components/UI/Button";
import Input from "@/Components/UI/Input";
import Select from "@/Components/UI/Select";
import Field from "@/Components/UI/Field";

/**
 * Series/folios por sucursal: prefijo y siguiente número por tipo de
 * documento. La asignación es atómica (lock + bitácora única), así que
 * nunca se repite un folio; el siguiente número no puede bajar del
 * último usado con ese prefijo.
 */
export default function DocumentSeries({ warehouses = [], series = [] }: any) {
    const [warehouseId, setWarehouseId] = useState(warehouses[0]?.id || "");
    const [drafts, setDrafts] = useState<Record<string, { prefix: string; next_number: string }>>({});
    const [saving, setSaving] = useState<string | null>(null);

    const rows = series.filter((s) => String(s.warehouse_id) === String(warehouseId));
    const keyFor = (s) => `${s.warehouse_id}:${s.document_type}:${s.cash_register_id || 0}`;
    const draftFor = (s) =>
        drafts[keyFor(s)] || {
            prefix: s.prefix,
            next_number: String(s.next_number),
        };
    const setDraft = (s, patch) =>
        setDrafts((d) => ({
            ...d,
            [keyFor(s)]: { ...draftFor(s), ...patch },
        }));

    const save = (s) => {
        const draft = draftFor(s);
        setSaving(keyFor(s));
        router.put(
            route("settings.document-series.update", [s.warehouse_id, s.document_type]),
            {
                prefix: draft.prefix,
                next_number: Number(draft.next_number),
                cash_register_id: s.cash_register_id || undefined,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success(`Serie ${s.label} actualizada`);
                    setDrafts((d) => {
                        const next = { ...d };
                        delete next[keyFor(s)];
                        return next;
                    });
                },
                onError: (err) =>
                    toast.error(err.next_number || err.prefix || "Revisa la serie"),
                onFinish: () => setSaving(null),
            }
        );
    };

    return (
        <DashboardLayout>
            <Head title="Series y folios" />
            <PageHeader
                title="Series y folios por sucursal"
                description="Prefijo y siguiente número de cada documento. El ticket de venta lleva además la serie propia de cada caja. Nunca se repite un folio: si dos series comparten prefijo, la segunda salta al siguiente número libre. Para secuencias limpias usa prefijo por sucursal/caja, ej. REN-VH- y TRX-C1-."
            />

            <div className="max-w-sm my-4">
                <Field label="Sucursal">
                    <Select value={warehouseId} onChange={(e) => setWarehouseId(e.target.value)}>
                        {warehouses.map((w) => (
                            <option key={w.id} value={w.id}>
                                {w.name} ({w.code})
                            </option>
                        ))}
                    </Select>
                </Field>
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-x-auto">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="text-left text-slate-500 border-b">
                            <th className="p-3">Documento</th>
                            <th>Prefijo</th>
                            <th>Siguiente número</th>
                            <th>Último usado</th>
                            <th>Siguiente folio</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((s) => {
                            const draft = draftFor(s);
                            const preview = `${draft.prefix}${String(Number(draft.next_number) || 0).padStart(6, "0")}`;
                            return (
                                <tr key={keyFor(s)} className="border-b last:border-0">
                                    <td className="p-3 font-semibold">{s.label}</td>
                                    <td className="pr-2 py-2">
                                        <Input
                                            value={draft.prefix}
                                            maxLength={30}
                                            onChange={(e) => setDraft(s, { prefix: e.target.value.toUpperCase() })}
                                        />
                                    </td>
                                    <td className="pr-2 py-2">
                                        <Input
                                            type="number"
                                            min="1"
                                            value={draft.next_number}
                                            onChange={(e) => setDraft(s, { next_number: e.target.value })}
                                        />
                                    </td>
                                    <td>{s.last_number ?? "—"}</td>
                                    <td className="font-mono">{preview}</td>
                                    <td className="p-3">
                                        <Button size="sm" disabled={saving === keyFor(s)} onClick={() => save(s)}>
                                            Guardar
                                        </Button>
                                    </td>
                                </tr>
                            );
                        })}
                        {rows.length === 0 && (
                            <tr>
                                <td colSpan={6} className="p-6 text-center text-slate-500">
                                    Sin sucursales activas.
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <p className="text-xs text-slate-500 mt-3">
                El siguiente número debe ser mayor que el último usado con ese prefijo en la
                sucursal. Los folios históricos no cambian.
            </p>
        </DashboardLayout>
    );
}
