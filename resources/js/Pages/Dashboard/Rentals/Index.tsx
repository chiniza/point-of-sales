import { useState } from "react";
import Table from "@/Components/UI/Table";
import DateTimeInput from "@/Components/UI/DateTimeInput";
import Checkbox from "@/Components/UI/Checkbox";
import { Head, router, useForm } from "@inertiajs/react";
import toast from "react-hot-toast";
import { IconFileTypePdf, IconPlus, IconPrinter } from "@tabler/icons-react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import PageHeader from "@/Components/UI/PageHeader";
import Button from "@/Components/UI/Button";
import Input from "@/Components/UI/Input";
import Select from "@/Components/UI/Select";
import Badge from "@/Components/UI/Badge";
import Field from "@/Components/UI/Field";
import { formatCurrency } from "@/Utils/format";

const TONES = { disponible: "success", rentado: "warning", mantenimiento: "danger", baja: "slate", activa: "primary", vencida: "danger", devuelta: "success", cancelada: "slate" };
const PAYMENT_OPTIONS = [["cash", "Efectivo (turno de caja)"], ["card", "Tarjeta"], ["bank_transfer", "Transferencia"], ["mercado_pago", "Mercado Pago"], ["pay_later", "Cobrar después (CxC)"]];
const fmt = (v) => (v ? new Date(v).toLocaleString("es-MX", { day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit" }) : "—");

export default function RentalsIndex({ units = [], rentals = [], summary = {} as any, products = [], customers = [], warehouses = [] }: any) {
    const [tab, setTab] = useState("rentals");
    const [returning, setReturning] = useState(null);
    const [printOnSave, setPrintOnSave] = useState(true);

    const unitForm = useForm({ product_id: "", warehouse_id: warehouses[0]?.id || "", serial_number: "", daily_rate: "", weekly_rate: "", monthly_rate: "", deposit_amount: "", late_fee_per_day: "", condition_notes: "" });
    const rentalForm = useForm({ rental_unit_id: "", customer_id: "", due_at: "", rate_type: "dia", notes: "", payment_method: "cash" });
    const returnForm = useForm({ warehouse_return_id: "", damage_charge: "", return_condition: "", to_maintenance: false, payment_method: "cash" });

    const submitUnit = (e) => { e.preventDefault(); unitForm.post(route("rentals.units.store"), { onSuccess: () => { toast.success("Unidad registrada"); unitForm.reset(); }, onError: () => toast.error("Revisa la unidad") }); };
    // Ticket al crear/devolver: se abre la pestaña en el clic (si no, el
    // navegador bloquea el popup) y al guardar se carga el ticket con
    // auto-impresión. El botón Ticket de cada renta reimprime.
    const ticketUrl = (id) => `${route("rentals.ticket", id)}?print=1`;
    const submitRental = (e) => {
        e.preventDefault();
        const win = printOnSave ? window.open("", "_blank") : null;
        rentalForm.post(route("rentals.store"), {
            onSuccess: (page: any) => {
                toast.success("Renta creada"); rentalForm.reset();
                const newest = page.props.rentals?.[0];
                if (win && newest) win.location.href = ticketUrl(newest.id); else win?.close();
            },
            onError: (err) => { win?.close(); toast.error(Object.values(err)[0] || "Revisa la renta"); },
        });
    };
    const submitReturn = (e) => {
        e.preventDefault();
        const win = printOnSave ? window.open("", "_blank") : null;
        const id = returning.id;
        returnForm.post(route("rentals.return", id), {
            onSuccess: () => {
                toast.success("Devolución registrada"); setReturning(null); returnForm.reset();
                if (win) win.location.href = ticketUrl(id);
            },
            onError: (err) => { win?.close(); toast.error(Object.values(err)[0] || "Revisa la devolución"); },
        });
    };
    const printCheckbox = (
        <label className="flex items-center gap-2 text-sm">
            <Checkbox checked={printOnSave} onChange={(e) => setPrintOnSave(e.target.checked)} />
            Imprimir ticket al guardar
        </label>
    );

    const available = units.filter((u) => u.status === "disponible");

    return (
        <DashboardLayout>
            <Head title="Rentas de equipo" />
            <PageHeader title="Rentas de equipo" description="Equipo médico por serie: depósito, tarifas día/semana/mes, devolución entre sucursales y contrato." />

            <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-3 my-4">
                {[["Disponibles", summary.disponibles], ["Rentadas", summary.rentadas], ["Mantenimiento", summary.mantenimiento], ["Rentas activas", summary.activas], ["Vencidas", summary.vencidas], ["Depósitos retenidos", formatCurrency(summary.depositos_retenidos || 0)]].map(([label, value]) => (
                    <div key={label} className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4">
                        <p className="text-xs text-slate-500">{label}</p>
                        <p className="text-xl font-bold">{value ?? 0}</p>
                    </div>
                ))}
            </div>

            <div className="flex gap-2 mb-4">
                <Button variant={tab === "rentals" ? "primary" : "secondary"} onClick={() => setTab("rentals")}>Rentas</Button>
                <Button variant={tab === "units" ? "primary" : "secondary"} onClick={() => setTab("units")}>Unidades por serie</Button>
            </div>

            {tab === "rentals" && (
                <>
                    <form onSubmit={submitRental} className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4 grid md:grid-cols-6 gap-3 mb-4">
                        <Field label="Unidad disponible" error={rentalForm.errors.rental_unit_id}>
                            <Select value={rentalForm.data.rental_unit_id} onChange={(e) => rentalForm.setData("rental_unit_id", e.target.value)}>
                                <option value="">Selecciona…</option>
                                {available.map((u) => <option key={u.id} value={u.id}>{u.product?.title} · Serie {u.serial_number} · {u.warehouse?.name}</option>)}
                            </Select>
                        </Field>
                        <Field label="Cliente registrado" error={rentalForm.errors.customer_id}>
                            <Select value={rentalForm.data.customer_id} onChange={(e) => rentalForm.setData("customer_id", e.target.value)}>
                                <option value="">Selecciona…</option>
                                {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                            </Select>
                        </Field>
                        <Field label="Tarifa" error={rentalForm.errors.rate_type}>
                            <Select value={rentalForm.data.rate_type} onChange={(e) => rentalForm.setData("rate_type", e.target.value)}>
                                <option value="dia">Por día</option><option value="semana">Por semana</option><option value="mes">Por mes</option>
                            </Select>
                        </Field>
                        <Field label="Fecha de devolución" error={rentalForm.errors.due_at}>
                            <DateTimeInput value={rentalForm.data.due_at} onChange={(e) => rentalForm.setData("due_at", e.target.value)} />
                        </Field>
                        <Field label="Cobro renta + depósito" error={rentalForm.errors.payment_method}>
                            <Select value={rentalForm.data.payment_method} onChange={(e) => rentalForm.setData("payment_method", e.target.value)}>
                                {PAYMENT_OPTIONS.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                            </Select>
                        </Field>
                        <div className="flex items-end gap-3"><Button type="submit" disabled={rentalForm.processing}><IconPlus size={16} /> Rentar</Button>{printCheckbox}</div>
                    </form>

                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-x-auto">
                        <Table className="w-full text-sm">
                            <Table.Thead><Table.Tr className="text-left text-slate-500 border-b"><Table.Th className="p-3">Folio</Table.Th><Table.Th>Equipo / serie</Table.Th><Table.Th>Cliente</Table.Th><Table.Th>Salida</Table.Th><Table.Th>Vence</Table.Th><Table.Th>Renta + depósito</Table.Th><Table.Th>Estado</Table.Th><Table.Th></Table.Th></Table.Tr></Table.Thead>
                            <Table.Tbody>
                                {rentals.map((r) => (
                                    <Table.Tr key={r.id} className="border-b last:border-0">
                                        <Table.Td className="p-3 font-semibold">{r.folio}</Table.Td>
                                        <Table.Td>{r.unit?.product?.title}<br /><span className="text-slate-500">Serie {r.unit?.serial_number}</span></Table.Td>
                                        <Table.Td>{r.customer?.name}<br /><span className="text-slate-500">{r.customer?.no_telp || ""}</span></Table.Td>
                                        <Table.Td>{r.warehouse_out?.name}<br /><span className="text-slate-500">{fmt(r.starts_at)}</span></Table.Td>
                                        <Table.Td>{fmt(r.due_at)}{r.returned_at && <><br /><span className="text-slate-500">Devuelta {fmt(r.returned_at)} en {r.warehouse_return?.name}</span></>}</Table.Td>
                                        <Table.Td>{formatCurrency(r.rent_total)} + {formatCurrency(r.deposit_amount)} dep.
                                            {r.receivable && <><br /><span className="text-slate-500">CxC {r.receivable.invoice}: pagado {formatCurrency(r.receivable.paid)} de {formatCurrency(r.receivable.total)} ({r.receivable.status})</span></>}
                                            {r.status === "devuelta" && <><br /><span className="text-slate-500">Atraso {formatCurrency(r.late_fee)} · Daño {formatCurrency(r.damage_charge)} · Regresa {formatCurrency(r.deposit_returned || 0)}</span></>}
                                        </Table.Td>
                                        <Table.Td><Badge tone={TONES[r.effective_status] || "slate"}>{r.effective_status}</Badge></Table.Td>
                                        <Table.Td className="p-3 whitespace-nowrap">
                                            <a className="inline-flex items-center gap-1 text-primary-600 mr-3" href={route("rentals.contract", r.id)} target="_blank" rel="noreferrer"><IconFileTypePdf size={16} /> Contrato</a>
                                            <a className="inline-flex items-center gap-1 text-primary-600 mr-3" href={ticketUrl(r.id)} target="_blank" rel="noreferrer"><IconPrinter size={16} /> Ticket</a>
                                            {r.status === "activa" && <Button size="sm" onClick={() => { setReturning(r); returnForm.setData("warehouse_return_id", r.warehouse_out_id); }}>Devolver</Button>}
                                        </Table.Td>
                                    </Table.Tr>
                                ))}
                                {rentals.length === 0 && <Table.Tr><Table.Td colSpan={8} className="p-6 text-center text-slate-500">Sin rentas todavía.</Table.Td></Table.Tr>}
                            </Table.Tbody>
                        </Table>
                    </div>

                    {returning && (
                        <form onSubmit={submitReturn} className="bg-amber-50 dark:bg-slate-900 rounded-xl border border-amber-200 p-4 grid md:grid-cols-5 gap-3 mt-4">
                            <p className="md:col-span-5 font-semibold">Devolución {returning.folio} — {returning.unit?.product?.title} serie {returning.unit?.serial_number}</p>
                            <Field label="Sucursal que recibe">
                                <Select value={returnForm.data.warehouse_return_id} onChange={(e) => returnForm.setData("warehouse_return_id", e.target.value)}>
                                    {warehouses.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
                                </Select>
                            </Field>
                            <Field label="Cargo por daño ($)">
                                <Input type="number" min="0" step="0.01" value={returnForm.data.damage_charge} onChange={(e) => returnForm.setData("damage_charge", e.target.value)} />
                            </Field>
                            <Field label="Estado al devolver">
                                <Input value={returnForm.data.return_condition} onChange={(e) => returnForm.setData("return_condition", e.target.value)} placeholder="Bueno / detalle…" />
                            </Field>
                            <Field label="Liquidación (cobro o regreso de depósito)" error={returnForm.errors.payment_method}>
                                <Select value={returnForm.data.payment_method} onChange={(e) => returnForm.setData("payment_method", e.target.value)}>
                                    {PAYMENT_OPTIONS.map(([value, label]) => <option key={value} value={value}>{label === "Cobrar después (CxC)" ? "Dejar saldo en CxC" : label}</option>)}
                                </Select>
                            </Field>
                            <div className="flex items-end gap-2">
                                <Button type="submit" disabled={returnForm.processing}>Registrar devolución</Button>
                                <Button type="button" variant="secondary" onClick={() => setReturning(null)}>Cancelar</Button>{printCheckbox}
                            </div>
                            <p className="md:col-span-5 text-xs text-slate-500">El cargo por atraso se calcula solo por días vencidos y se descuenta del depósito junto con el daño. Al registrar se cobra lo que falte o se regresa el depósito según el método elegido; efectivo entra/sale del turno de la sucursal que recibe.</p>
                        </form>
                    )}
                </>
            )}

            {tab === "units" && (
                <>
                    <form onSubmit={submitUnit} className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4 grid md:grid-cols-4 gap-3 mb-4">
                        <Field label="Producto" error={unitForm.errors.product_id}>
                            <Select value={unitForm.data.product_id} onChange={(e) => unitForm.setData("product_id", e.target.value)}>
                                <option value="">Selecciona…</option>
                                {products.map((p) => <option key={p.id} value={p.id}>{p.title}</option>)}
                            </Select>
                        </Field>
                        <Field label="Sucursal" error={unitForm.errors.warehouse_id}>
                            <Select value={unitForm.data.warehouse_id} onChange={(e) => unitForm.setData("warehouse_id", e.target.value)}>
                                {warehouses.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
                            </Select>
                        </Field>
                        <Field label="Número de serie" error={unitForm.errors.serial_number}>
                            <Input value={unitForm.data.serial_number} onChange={(e) => unitForm.setData("serial_number", e.target.value)} />
                        </Field>
                        <Field label="Depósito ($)">
                            <Input type="number" min="0" step="0.01" value={unitForm.data.deposit_amount} onChange={(e) => unitForm.setData("deposit_amount", e.target.value)} />
                        </Field>
                        <Field label="Tarifa día ($)"><Input type="number" min="0" step="0.01" value={unitForm.data.daily_rate} onChange={(e) => unitForm.setData("daily_rate", e.target.value)} /></Field>
                        <Field label="Tarifa semana ($)"><Input type="number" min="0" step="0.01" value={unitForm.data.weekly_rate} onChange={(e) => unitForm.setData("weekly_rate", e.target.value)} /></Field>
                        <Field label="Tarifa mes ($)"><Input type="number" min="0" step="0.01" value={unitForm.data.monthly_rate} onChange={(e) => unitForm.setData("monthly_rate", e.target.value)} /></Field>
                        <Field label="Cargo atraso/día ($)"><Input type="number" min="0" step="0.01" value={unitForm.data.late_fee_per_day} onChange={(e) => unitForm.setData("late_fee_per_day", e.target.value)} /></Field>
                        <div className="flex items-end"><Button type="submit" disabled={unitForm.processing}><IconPlus size={16} /> Agregar unidad</Button></div>
                    </form>

                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-x-auto">
                        <Table className="w-full text-sm">
                            <Table.Thead><Table.Tr className="text-left text-slate-500 border-b"><Table.Th className="p-3">Equipo</Table.Th><Table.Th>Serie</Table.Th><Table.Th>Sucursal</Table.Th><Table.Th>Tarifas día/sem/mes</Table.Th><Table.Th>Depósito</Table.Th><Table.Th>Estado</Table.Th><Table.Th></Table.Th></Table.Tr></Table.Thead>
                            <Table.Tbody>
                                {units.map((u) => (
                                    <Table.Tr key={u.id} className="border-b last:border-0">
                                        <Table.Td className="p-3">{u.product?.title}</Table.Td><Table.Td>{u.serial_number}</Table.Td><Table.Td>{u.warehouse?.name}</Table.Td>
                                        <Table.Td>{formatCurrency(u.daily_rate)} / {formatCurrency(u.weekly_rate)} / {formatCurrency(u.monthly_rate)}</Table.Td>
                                        <Table.Td>{formatCurrency(u.deposit_amount)}</Table.Td>
                                        <Table.Td><Badge tone={TONES[u.status] || "slate"}>{u.status}</Badge></Table.Td>
                                        <Table.Td className="p-3">
                                            {u.status !== "rentado" && (
                                                <Select value={u.status} onChange={(e) => router.patch(route("rentals.units.update", u.id), { status: e.target.value }, { preserveScroll: true })}>
                                                    <option value="disponible">disponible</option><option value="mantenimiento">mantenimiento</option><option value="baja">baja</option>
                                                </Select>
                                            )}
                                        </Table.Td>
                                    </Table.Tr>
                                ))}
                                {units.length === 0 && <Table.Tr><Table.Td colSpan={7} className="p-6 text-center text-slate-500">Sin unidades. Agrega el equipo con su serie y tarifas.</Table.Td></Table.Tr>}
                            </Table.Tbody>
                        </Table>
                    </div>
                </>
            )}
        </DashboardLayout>
    );
}
