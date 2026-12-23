# Resumen para Muse de Jesús (Xhu) — retest dev POS/ERP

Hola. Michell pidió que al terminar volvieras a revisar en **dev** (`https://dev.pos.tiendahealthcare.com`). No prod, no dinero real, no mensajes a clientes. Magic login sigue encendido solo en dev por orden de Michell; usa el acceso que te pase Michell/el padre, no compartas tokens.

## Qué cambió desde tu revisión

- Venta completa, stock por almacén y folios coherentes en dev.
- Descuento con motivo/tope/no $0; IVA incluido sin signo falso en resumen.
- Hora tienda America/Monterrey; menú por módulos, Rentas en Ventas, Clientes módulo propio.
- Crédito: límite obligatorio en ficha de cliente, POS solo consulta/bloquea; vencido cuenta contra límite.
- Envío guarda cliente por teléfono; búsqueda cliente por nombre/correo/teléfono/RFC; teléfono rescata datos/última dirección e historial recurrente.
- Inventario: lote/cuarentena/FEFO, kardex valuado, conteo jueves ciego con trampas rotadas (sin repetir últimos 4), quien cuenta no aprueba.
- Dinero: ledger inmutable en centavos por método/cuenta, referencia manual tarjeta/MP/transferencia, conciliación por referencia, caja ciega denominaciones, renta/depósito a caja y devolución liquida.
- Compras/CxP 3-way, idempotencia, roles sin `*-access` total, scope sucursal fail-closed, segunda caja/folios, búsqueda acentos/marca/EAN caja, métodos pago servidor, existencias lado a lado, errores honestos.
- WhatsApp: QR ya apareció en dev tras parche `/login` data-ref. **No escaneado todavía**; no envíes mensajes de prueba a clientes.
- Offline: lote parcial, reintento duplicate, conflicto fingerprint incluye referencia; corregida sincroniza.
- Backup: hash/restore drill en disco privado probado en tests; **bucket externo aún no**.
- Impresión: bytes ESC/POS/CP850/corte/cajón y copia sin cajón probados en tests; **impresora física aún no**.
- CFDI: cascada persona→régimen→uso, forma pago = ticket, global/REP existentes, PAC fake solo dev/test marcado fake; **PAC/CSD real aún no, no timbra SAT**.
- Import productos: simulación dry-run sin guardar.

## Retest pedido (operado, no solo lectura)

1. **QR WhatsApp:** entra a Configuración > WhatsApp, pulsa conectar y confirma si QR aparece/rota sin timeout Socket. No escanees con número real ni envíes mensajes salvo que Michell lo autorice en ese momento.
2. **Venta/stock/folios:** venta demo identificable, verifica folio siguiente, stock almacén correcto baja, otro almacén no, total/historial y logs sin 500/404.
3. **Dinero:** split efectivo + MP/tarjeta con referencia manual; verifica tender, ledger/cuentas separadas, caja esperada solo efectivo y conciliación referencia. Prueba descuento sobre tope/$0: debe bloquear/pedir autorización, no completar.
4. **IVA/descuento:** producto IVA incluido y 0%; subtotal/IVA/total deben reconciliar sin `+ IVA` falso. Descuento con motivo dentro de tope y sobre tope.
5. **Timezone:** hora visible, ticket, renta vencimiento, auditoría y corte deben ser America/Monterrey, sin +6h.
6. **Offline/backup/CFDI fake:** si puedes simular offline, cola/reintento sin duplicar; backup solo verifica UI/estado, no restore sobre dev sin autorización; CFDI global/REP y PAC fake/simulado sin UUID real inventado. No actives fake si no está configurado.
7. **Regresión tuya:** compra precio no múltiplo de 100, renta cobra/devolución, cupón POS, comisiones suma exacta, crédito sin límite bloquea, búsqueda `collarin`/marca/EAN caja, método pago deshabilitado rechazado servidor.

## Reporta

- P0/P1/P2 con pasos, folio, montos antes/después, sucursal/almacén/caja, hora local y captura/log si aplica.
- Distingue verificado operando vs no verificado físico/externo: QR escaneado, bucket externo, impresora/cajón, PAC/CSD, MP/terminal real, datos reales, prod.
- No borres datos preexistentes; usa registros DEMO/RETEST identificables. Cierra pestañas que no uses.
