import { Head, useForm, usePage } from "@inertiajs/react";
import PageHeader from "@/Components/UI/PageHeader";
import Input from "@/Components/UI/Input";
import Select from "@/Components/UI/Select";
import Button from "@/Components/UI/Button";

export default function Autofactura({ catalogs, dias, factura }) {
    const { errors } = usePage().props;
    const form = useForm({
        folio_ticket: "",
        total: "",
        rfc: "",
        nombre: "",
        regimen: "612",
        cp: "",
        uso_cfdi: "G03",
        email: "",
    });

    return (
        <main className="mx-auto max-w-xl p-6">
            <Head title="Autofactura — Tienda Médica Health Care" />
            <PageHeader
                title="Factura tu remisión"
                description={`Tienda Médica Health Care. Tienes ${dias} días desde tu compra para facturar tu remisión (el folio viene en tu ticket).`}
            />

            {factura ? (
                <div className="mt-6 rounded-xl border border-emerald-300 bg-emerald-50 p-5">
                    <p className="font-semibold">
                        Factura {factura.serie}-{factura.folio} generada por ${Number(factura.total).toFixed(2)}
                    </p>
                    <p className="mt-1 text-sm">
                        {factura.uuid
                            ? `UUID: ${factura.uuid}${factura.email ? ` — te enviamos el XML y PDF a ${factura.email}.` : ""}`
                            : factura.email
                              ? `Quedó pendiente de timbrar; en cuanto se timbre te enviamos el XML y PDF a ${factura.email}.`
                              : "Quedó pendiente de timbrar. Guarda el folio de la factura para pedir tu XML y PDF en tienda."}
                    </p>
                </div>
            ) : (
                <form
                    className="mt-6 grid gap-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(route("autofactura.store"));
                    }}
                >
                    {Object.values(errors || {}).map((e, i) => (
                        <p key={i} className="rounded-lg bg-red-50 p-3 text-sm text-red-800">{String(e)}</p>
                    ))}
                    <Input placeholder="Folio de la remisión (en tu ticket)" value={form.data.folio_ticket} onChange={(e) => form.setData("folio_ticket", e.target.value)} required />
                    <Input placeholder="Total de la remisión" type="number" step="0.01" min="0" value={form.data.total} onChange={(e) => form.setData("total", e.target.value)} required />
                    <Input placeholder="RFC" value={form.data.rfc} onChange={(e) => form.setData("rfc", e.target.value.toUpperCase())} required />
                    <Input placeholder="Razón social (como en tu constancia)" value={form.data.nombre} onChange={(e) => form.setData("nombre", e.target.value)} required />
                    <Select value={form.data.regimen} onChange={(e) => form.setData("regimen", e.target.value)}>
                        {Object.entries(catalogs.regimenes || {}).map(([value, label]) => (
                            <option key={value} value={value}>{value} — {String(label)}</option>
                        ))}
                    </Select>
                    <Input placeholder="Código postal fiscal" maxLength={5} value={form.data.cp} onChange={(e) => form.setData("cp", e.target.value)} required />
                    <Select value={form.data.uso_cfdi} onChange={(e) => form.setData("uso_cfdi", e.target.value)}>
                        {Object.entries(catalogs.usos || {}).map(([value, label]) => (
                            <option key={value} value={value}>{value} — {String(label)}</option>
                        ))}
                    </Select>
                    <Input placeholder="Correo para recibir tu factura" type="email" value={form.data.email} onChange={(e) => form.setData("email", e.target.value)} />
                    <Button type="submit" disabled={form.processing}>
                        Generar factura
                    </Button>
                </form>
            )}
        </main>
    );
}
