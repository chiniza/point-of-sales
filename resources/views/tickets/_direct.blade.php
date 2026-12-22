{{-- Impresión directa a térmica (red o WebUSB) sin diálogo del navegador.
     Solo si no hay térmica conectada se ofrece window.print() como respaldo.
     Variables: $networkUrl, $autoPrint, $printerMode, $ticketText, $autoCut, $openDrawer --}}
<div class="toolbar" style="max-width:{{ $paperWidth ?? '80mm' }};margin:12px auto 0;display:flex;gap:8px;flex-wrap:wrap">
    <button type="button" id="directBtn" style="flex:1;padding:10px;border:0;border-radius:8px;background:#0053E2;color:#fff;font-weight:bold;cursor:pointer">Imprimir en térmica</button>
    <button type="button" id="browserBtn" style="flex:1;padding:10px;border:0;border-radius:8px;background:#FF7700;color:#fff;font-weight:bold;cursor:pointer">Imprimir con el navegador</button>
</div>
<p id="printStatus" style="max-width:{{ $paperWidth ?? '80mm' }};margin:8px auto 0;font-size:12px;color:#475569;text-align:center"></p>
<script>
(function () {
    var networkUrl = @json($networkUrl);
    var printerMode = @json($printerMode ?? 'usb');
    var ticketText = @json($ticketText);
    var autoCut = @json($autoCut ?? true);
    var openDrawer = @json($openDrawer ?? false);
    var status = document.getElementById('printStatus');
    var directBtn = document.getElementById('directBtn');

    function setStatus(msg) { status.textContent = msg; }

    function escposBytes() {
        var body = new TextEncoder().encode(ticketText + '\n\n');
        var tail = [];
        if (openDrawer) tail.push(0x1b, 0x70, 0x00, 0x19, 0xfa);
        if (autoCut) tail.push(0x1d, 0x56, 0x42, 0x00);
        var bytes = new Uint8Array(2 + body.length + tail.length);
        bytes[0] = 0x1b; bytes[1] = 0x40;
        bytes.set(body, 2);
        bytes.set(tail, 2 + body.length);
        return bytes;
    }

    async function printNetwork() {
        var res = await fetch(networkUrl, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                'Accept': 'application/json',
            },
        });
        var data = await res.json().catch(function () { return {}; });
        if (!res.ok) throw new Error(data.message || 'No se pudo imprimir en la térmica de red.');
    }

    async function configure(device) {
        await device.open();
        if (device.configuration === null) await device.selectConfiguration(1);
        var candidates = [];
        (device.configuration.interfaces || []).forEach(function (iface) {
            iface.alternates.forEach(function (alt) { candidates.push({ iface: iface, alt: alt }); });
        });
        var candidate = candidates.find(function (c) { return c.alt.interfaceClass === 7; })
            || candidates.find(function (c) { return c.alt.endpoints.some(function (e) { return e.direction === 'out'; }); });
        var endpoint = candidate && candidate.alt.endpoints.find(function (e) { return e.direction === 'out'; });
        if (!candidate || !endpoint) throw new Error('La impresora no expone una interfaz de impresión USB.');
        await device.claimInterface(candidate.iface.interfaceNumber);
        return endpoint.endpointNumber;
    }

    // allowRequest=false: solo impresora ya autorizada (sin selector).
    async function printUsb(allowRequest) {
        if (!navigator.usb) throw new Error('Este navegador no soporta WebUSB (usa Chrome/Edge).');
        var devices = await navigator.usb.getDevices();
        var device = devices[0] || null;
        if (!device && allowRequest) device = await navigator.usb.requestDevice({ filters: [] });
        if (!device) throw new Error('Sin impresora térmica conectada.');
        var endpoint = await configure(device);
        await device.transferOut(endpoint, escposBytes());
    }

    async function printDirect(allowRequest) {
        if (printerMode === 'network') return printNetwork();
        return printUsb(allowRequest);
    }

    directBtn.addEventListener('click', async function () {
        directBtn.disabled = true;
        try {
            await printDirect(true);
            setStatus('Ticket enviado a la impresora térmica.');
        } catch (e) {
            setStatus((e && e.message ? e.message : 'No se pudo imprimir en la térmica.')
                + ' Puedes usar "Imprimir con el navegador" como respaldo.');
        } finally {
            directBtn.disabled = false;
        }
    });

    document.getElementById('browserBtn').addEventListener('click', function () { window.print(); });

    @if($autoPrint ?? false)
    window.addEventListener('load', async function () {
        try {
            await printDirect(false);
            setStatus('Ticket impreso en la térmica.');
            setTimeout(function () { window.close(); }, 800);
        } catch (e) {
            // Sin térmica conectada: respaldo claro con el diálogo del navegador.
            setStatus('Sin impresora térmica conectada: se abre la impresión del navegador como respaldo.');
            setTimeout(function () { window.print(); }, 250);
        }
    });
    @endif
})();
</script>
