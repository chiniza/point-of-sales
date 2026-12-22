import { useState } from "react";
import { Head, router, useForm, usePage } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import PageHeader from "@/Components/UI/PageHeader";
import Button from "@/Components/UI/Button";
import Input from "@/Components/UI/Input";
import Select from "@/Components/UI/Select";
import Badge from "@/Components/UI/Badge";
import Pagination from "@/Components/App/Pagination";
import Table from "@/Components/UI/Table";
import DateInput from "@/Components/UI/DateInput";
import hasAnyPermission from "@/Utils/Permission";

const money = (v) =>
    `$${Number(v || 0).toLocaleString("es-MX", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

const statusLabel = {
    pendiente_timbrar: "Pendiente de timbrar",
    timbrada: "Timbrada",
    cancelada: "Cancelada",
    error: "Error",
    borrador: "Borrador",
};

const todayLocal = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
};

export default function Index({ invoices, pendientes, catalogs, filters }) {
    const { errors, auth } = usePage().props;
    const canCreate = hasAnyPermission(["cfdi-create"], null, auth);
    const canCancel = hasAnyPermission(["cfdi-cancel"], null, auth);
    const [search, setSearch] = useState(filters?.search || "");
    const [status, setStatus] = useState(filters?.status || "");
    const [selected, setSelected] = useState(null);
    const [cancelFor, setCancelFor] = useState(null);
    const [paymentFor, setPaymentFor] = useState(null);

    const form = useForm({
        transaction_id: "",
        rfc: "",
        nombre: "",
        regimen: "612",
        cp: "",
        uso_cfdi: "G03",
        email: "",
        metodo_pago: "PUE",
        forma_pago: "",
    });
    const globalForm = useForm({
        fecha: todayLocal(),
        periodicidad: "01",
    });
    const cancelForm = useForm({ motivo: "02", folio_sustitucion: "" });
    const paymentForm = useForm({
        monto: "",
        forma_pago: "03",
        fecha_pago: todayLocal(),
        num_operacion: "",
    });

    const pickSale = (sale) => {
        setSelected(sale);
        form.setData({
            ...form.data,
            transaction_id: sale.id,
            rfc: sale.customer?.rfc || "",
            nombre: sale.customer?.razon_social || sale.customer?.name || "",
            regimen: sale.customer?.regimen_fiscal || "612",
            cp: sale.customer?.codigo_postal_fiscal || "",
            uso_cfdi: sale.customer?.uso_cfdi || "G03",
            email: sale.customer?.email_facturacion || "",
        });
    };

    const errorList = Object.values(errors || {});

    return (
        <DashboardLayout>
            <Head title="Facturación CFDI" />
            <div className="space-y-6 p-4">
                <PageHeader
                    title="Facturación CFDI 4.0"
                    description={`PAC: ${catalogs.pacDriver} (pendiente de contratar: único pendiente del módulo). Sin PAC las facturas quedan pendientes de timbrar, sin UUID. El documento de venta por default es la remisión; factura solo es este CFDI.`}
                />
                {!catalogs.emisorConfigurado && (
                    <div className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-800">
                        Falta configurar el RFC del emisor (CFDI_EMISOR_RFC): no se puede generar ninguna factura hasta llenarlo en el entorno.
                    </div>
                )}
                {errorList.length > 0 && (
                    <div className="rounded-xl border border-red-300 bg-red-50 p-4 text-red-800">
                        {errorList.map((e, i) => (
                            <p key={i}>{e}</p>
                        ))}
                    </div>
                )}

                <div className="grid gap-6 xl:grid-cols-2">
                    <section className="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                        <h2 className="mb-3 font-semibold">Facturar una remisión</h2>
                        <Select
                            value={selected?.id || ""}
                            onChange={(e) => {
                                const sale = pendientes.find((p) => String(p.id) === e.target.value);
                                if (sale) pickSale(sale);
                            }}
                        >
                            <option value="">Elige una remisión pagada sin facturar…</option>
                            {pendientes.map((p) => (
                                <option key={p.id} value={p.id}>
                                    Remisión {p.invoice} · {money(p.grand_total)} · {p.customer?.name || "Venta a público"}
                                </option>
                            ))}
                        </Select>
                        <form
                            className="mt-4 grid gap-3 md:grid-cols-2"
                            onSubmit={(e) => {
                                e.preventDefault();
                                form.post(route("cfdi.store"), { preserveScroll: true });
                            }}
                        >
                            <Input placeholder="RFC" value={form.data.rfc} onChange={(e) => form.setData("rfc", e.target.value.toUpperCase())} required />
                            <Input placeholder="Razón social (como en la constancia)" value={form.data.nombre} onChange={(e) => form.setData("nombre", e.target.value)} required />
                            <Select value={form.data.regimen} onChange={(e) => form.setData("regimen", e.target.value)}>
                                {Object.entries(catalogs.regimenes || {}).map(([value, label]) => (<option key={value} value={value}>{value} — {String(label)}</option>))}
                            </Select>
                            <Input placeholder="Código postal fiscal" maxLength={5} value={form.data.cp} onChange={(e) => form.setData("cp", e.target.value)} required />
                            <Select value={form.data.uso_cfdi} onChange={(e) => form.setData("uso_cfdi", e.target.value)}>
                                {Object.entries(catalogs.usos || {}).map(([value, label]) => (<option key={value} value={value}>{value} — {String(label)}</option>))}
                            </Select>
                            <Input placeholder="Correo para enviar la factura timbrada (XML + PDF)" type="email" value={form.data.email} onChange={(e) => form.setData("email", e.target.value)} />
                            <Select value={form.data.metodo_pago} onChange={(e) => form.setData("metodo_pago", e.target.value)}>
                                {Object.entries(catalogs.metodosPago || {}).map(([value, label]) => (<option key={value} value={value}>{value} — {String(label)}</option>))}
                            </Select>
                            <Select value={form.data.forma_pago} onChange={(e) => form.setData("forma_pago", e.target.value)}>
                                <option value="">Forma de pago (según el ticket)</option>
                                {Object.entries(catalogs.formasPago || {}).map(([value, label]) => (<option key={value} value={value}>{value} — {String(label)}</option>))}
                            </Select>
                            <Button type="submit" disabled={!form.data.transaction_id || form.processing}>
                                Generar factura
                            </Button>
                        </form>
                    </section>

                    <section className="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                        <h2 className="mb-3 font-semibold">Factura global del periodo</h2>
                        <p className="mb-3 text-sm text-slate-500">
                            Agrupa las remisiones pagadas sin facturar del periodo elegido (diario, semanal, quincenal, mensual o bimestral) a RFC genérico XAXX010101000 (público en general).
                        </p>
                        <form
                            className="flex flex-wrap gap-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                globalForm.post(route("cfdi.global"), { preserveScroll: true });
                            }}
                        >
                            <DateInput value={globalForm.data.fecha} onChange={(e) => globalForm.setData("fecha", e.target.value)} required />
                            <Select value={globalForm.data.periodicidad} onChange={(e) => globalForm.setData("periodicidad", e.target.value)}>
                                {Object.entries(catalogs.periodicidades || {}).map(([value, label]) => (<option key={value} value={value}>{value} — {String(label)}</option>))}
                            </Select>
                            <Button type="submit" disabled={globalForm.processing}>
                                Generar global
                            </Button>
                        </form>
                        <p className="mt-4 text-sm text-slate-500">
                            Portal de autofactura para clientes: <a className="underline" href="/autofactura">/autofactura</a>
                        </p>
                    </section>
                </div>

                <section className="overflow-x-auto rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                    <form
                        className="flex flex-wrap gap-3 p-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            router.get(route("cfdi.index"), { search, status }, { preserveState: true });
                        }}
                    >
                        <Input placeholder="Buscar folio, RFC, receptor o UUID" value={search} onChange={(e) => setSearch(e.target.value)} />
                        <Select value={status} onChange={(e) => setStatus(e.target.value)}>
                            <option value="">Todos los estados</option>
                            {Object.entries(statusLabel).map(([value, label]) => (<option key={value} value={value}>{label}</option>))}
                        </Select>
                        <Button type="submit">Buscar</Button>
                    </form>
                    <Table>
                        <Table.Thead>
                            <Table.Tr>
                                <Table.Th>Folio</Table.Th>
                                <Table.Th>Receptor</Table.Th>
                                <Table.Th>Tipo</Table.Th>
                                <Table.Th align="right">Total</Table.Th>
                                <Table.Th>Estado</Table.Th>
                                <Table.Th>UUID</Table.Th>
                                <Table.Th>Acciones</Table.Th>
                            </Table.Tr>
                        </Table.Thead>
                        <Table.Tbody>
                            {(invoices.data || []).map((inv) => (
                                <Table.Tr key={inv.id}>
                                    <Table.Td>{inv.serie}-{inv.folio}</Table.Td>
                                    <Table.Td>
                                        {inv.receptor_nombre}
                                        <div className="text-xs text-slate-500">{inv.receptor_rfc}</div>
                                    </Table.Td>
                                    <Table.Td>{inv.tipo === "P" ? "Complemento pago" : inv.es_global ? "Global" : "Ingreso"}</Table.Td>
                                    <Table.Td align="right">{money(inv.total)}</Table.Td>
                                    <Table.Td><Badge>{statusLabel[inv.status] || inv.status}</Badge></Table.Td>
                                    <Table.Td>{inv.uuid || "—"}</Table.Td>
                                    <Table.Td>
                                        <a className="underline" href={route("cfdi.xml", inv.id)}>XML</a>
                                        <a className="underline" href={route("cfdi.pdf", inv.id)}>PDF</a>
                                        {canCreate && (inv.status === "pendiente_timbrar" || inv.status === "error") && (
                                            <Button type="button" onClick={() => router.post(route("cfdi.retry-stamp", inv.id), {}, { preserveScroll: true })}>
                                                Timbrar
                                            </Button>
                                        )}
                                        {canCreate && inv.metodo_pago === "PPD" && inv.tipo === "I" && inv.status === "timbrada" && (
                                            <Button type="button" onClick={() => setPaymentFor(inv)}>Registrar pago (REP)</Button>
                                        )}
                                        {inv.metodo_pago === "PPD" && inv.tipo === "I" && inv.status !== "timbrada" && inv.status !== "cancelada" && (
                                            <span className="text-xs text-slate-500">REP al timbrar</span>
                                        )}
                                        {canCancel && inv.status !== "cancelada" && (
                                            <Button type="button" onClick={() => setCancelFor(inv)}>Cancelar</Button>
                                        )}
                                    </Table.Td>
                                </Table.Tr>
                            ))}
                        </Table.Tbody>
                    </Table>
                    <div className="p-3">
                        <Pagination links={invoices.links} />
                    </div>
                </section>

                {cancelFor && (
                    <form
                        className="rounded-xl border border-red-200 bg-white p-5 dark:bg-slate-900"
                        onSubmit={(e) => {
                            e.preventDefault();
                            cancelForm.post(route("cfdi.cancel", cancelFor.id), {
                                preserveScroll: true,
                                onSuccess: () => setCancelFor(null),
                            });
                        }}
                    >
                        <h3 className="mb-3 font-semibold">Cancelar {cancelFor.serie}-{cancelFor.folio}</h3>
                        <div className="flex flex-wrap gap-3">
                            <Select value={cancelForm.data.motivo} onChange={(e) => cancelForm.setData("motivo", e.target.value)}>
                                {Object.entries(catalogs.motivosCancelacion || {}).map(([value, label]) => (<option key={value} value={value}>{value} — {String(label)}</option>))}
                            </Select>
                            {cancelForm.data.motivo === "01" && (
                                <Input placeholder="UUID de la factura que sustituye" value={cancelForm.data.folio_sustitucion} onChange={(e) => cancelForm.setData("folio_sustitucion", e.target.value)} required />
                            )}
                            <Button type="submit">Confirmar cancelación</Button>
                            <Button type="button" onClick={() => setCancelFor(null)}>Cerrar</Button>
                        </div>
                    </form>
                )}

                {paymentFor && (
                    <form
                        className="rounded-xl border border-slate-200 bg-white p-5 dark:bg-slate-900"
                        onSubmit={(e) => {
                            e.preventDefault();
                            paymentForm.post(route("cfdi.payment", paymentFor.id), {
                                preserveScroll: true,
                                onSuccess: () => setPaymentFor(null),
                            });
                        }}
                    >
                        <h3 className="mb-3 font-semibold">Complemento de pago de {paymentFor.serie}-{paymentFor.folio} ({money(paymentFor.total)})</h3>
                        <div className="flex flex-wrap gap-3">
                            <Input type="number" step="0.01" min="0.01" placeholder="Monto pagado" value={paymentForm.data.monto} onChange={(e) => paymentForm.setData("monto", e.target.value)} required />
                            <Select value={paymentForm.data.forma_pago} onChange={(e) => paymentForm.setData("forma_pago", e.target.value)}>
                                {Object.entries(catalogs.formasPago || {}).map(([value, label]) => (<option key={value} value={value}>{value} — {String(label)}</option>))}
                            </Select>
                            <DateInput value={paymentForm.data.fecha_pago} onChange={(e) => paymentForm.setData("fecha_pago", e.target.value)} />
                            <Input placeholder="Número de operación" value={paymentForm.data.num_operacion} onChange={(e) => paymentForm.setData("num_operacion", e.target.value)} />
                            <Button type="submit">Generar complemento</Button>
                            <Button type="button" onClick={() => setPaymentFor(null)}>Cerrar</Button>
                        </div>
                    </form>
                )}
            </div>
        </DashboardLayout>
    );
}
