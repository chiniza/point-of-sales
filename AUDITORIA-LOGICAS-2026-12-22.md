# Auditoría de lógicas TMHC — 2026-12-22

Alcance: ventas, stock multi-sucursal, transferencias, crédito, cotizaciones, rentas, comisiones, metas, delivery, CFDI, pagos, offline, permisos, reportes, white label, i18n, API, WhatsApp. Solo lectura, salvo el arreglo de búsqueda POS pedido aparte. Sin push ni deploy. Hallazgos verificados en código salvo donde dice sospecha.

## Veredicto
El sistema sirve para seguir probando en dev, pero NO para operar dinero real todavía. Hay fugas directas en devoluciones, offline delivery roto, doble cobro de cotización, comisiones mal calculadas con descuento/envío y permisos de cajero demasiado amplios. Todo arreglo debe ir primero a dev/dev.pos y pasar a main/prod solo con sí de Michell.

## Arreglo hecho: búsqueda POS por nombre, EAN y SKU
Faltaba SKU en POS web (ni siquiera se enviaba al frontend), scan API y searchProduct web solo resolvían EAN. Ahora: parcial nombre/EAN/SKU sin mayúsculas, Enter/escáner/cámara exacto EAN o SKU (online y offline, gana EAN si colisiona), API catálogo ordena exacto primero, placeholder "Buscar por nombre, EAN o SKU…". Tests PHP 20/75 aserciones OK, JS 24/25 (fallo preexistente precio 18.000), typecheck OK. Límites: catálogo solo stock>0 en sucursal, nombre no insensible a acentos.

## P0 — arreglar antes de operar
1. **Devoluciones reembolsan de más.** `SalesReturnService.php:95-96` multiplica total de línea × qty devuelta (3×$100, devolver 3 = $900). Además `exchange_unit_price` lo fija el cliente sin tope, renglones duplicados no se acumulan, no prorratea descuentos. Completar dos veces (doble clic) repone y reembolsa doble: `CompleteSalesReturnAction.php:30` valida estado fuera de transacción sin lock; cambio valida stock agregado no sucursal (pivot negativo), reposición sin fila pivot se pierde, compuestos/lotes no se revierten.
2. **Offline delivery nunca sincroniza y contamina el POS.** `SyncTransactionsRequest` no declara campos delivery/salesperson, `validated()` los descarta; con delivery intel encendido la venta falla siempre y reintenta, envío local puede cobrarse. Sync fallido deja carritos huérfanos que la siguiente venta online cobra duplicados (`SyncController.php:195-237` sin deleteCarts en catch). Cola >50 ventas nunca sincroniza (flush manda todo, servidor acepta 50). Venta offline cae en turno/sucursal de sincronización, no de venta. Precio servidor recalculado puede descuadrar tenders ya cobrados sin flujo de ajuste.
3. **Cotización cobrable dos veces a precio bloqueado.** Dos cajeros o hold + reconvertir; al cobrar no se revalida vigencia/estado/cliente/partidas (`CheckoutService.php:156-159` solo marca convertida). Subir qty conserva precio especial. Editar/borrar cotización cargada no invalida carrito. Descuento viaja por query param editable.
4. **Sucursal sin fila product_warehouse vende stock de la otra.** Producto nace con pivot en un almacén; checkout sin pivot cae a agregado global (`CheckoutService.php:303-313`), alcanzable vía sync offline. Reconcile --fix resucita unidades vendidas.
5. **Comisión mal calculada con descuento y paquetería.** Base = grand − tax_total − envío, pero tax_total es pre-descuento e incluye IVA de envío que se resta otra vez (`Transaction.php:147-150`, `LoyaltyService.php:225-247`). Ejemplo $1,160 −$116 descuento: base $884 vs $900 correctos. IVA ticket también sobreestimado con descuento; envío 0% sin IVA; redondeo pesos vs CFDI centavos.
6. **Permisos: cajero puede casi todo.** Settings tienda/marca/impresora/lealtad/metas solo piden `dashboard-access` (web y API) que cajero tiene. SVG logo sin sanitizar en disco público = XSS almacenado. API más débil que web: confirmar pago, devoluciones, traspasos, proveedores CRUD bajo permiso de lectura. `salesperson_id` acepta cualquier usuario: desviar comisión/meta. Metas editables por cajero/gerente sin auditoría.
7. **Descuento manual ilimitado, aprobación después de cobrar.** Hasta 100% sin tope por rol; umbrales default apagados. Rechazo posterior deja total mayor sin receivable ni cobro de diferencia, puntos/IVA como si descuento siguiera; crédito fantasma incluso a Venta a Público.
8. **Precio multi-unidad/fracciones mal cobrado.** Pricing ignora unit_id/conversión: caja ×12 cobra precio pieza y descuenta 12. Qty 0.5 cobra $0 y descuenta stock; 1.9 cobra 1 descuenta 2. Impacto según uso real de cajas/fracciones.
9. **Rentas API libera unidad rentada.** API updateUnit acepta status disponible/warehouse sin guarda que web sí tiene: doble renta misma serie. Overrides ocultos rate/deposit/late_fee/periods arbitrarios sin permiso ni auditoría. Periodos con round subcobran (10 días=1 semana, 44=1 mes). Cancelar vencida devuelve depósito completo. Sin registro de cobro: renta/depósito/mora no entran a caja ni receivable.
10. **CFDI global/REP inválidos al timbrar.** Global pierde ventas ObjetoImp 01 (total $0 si todas) y distorsiona mixtas; 03/04 tratados como 02. REP tasa IVA mezclada ~6.8% inexistente en facturas 16+0, el caso típico TMHC. REP/cancelación sin validar timbrada, saldo suma REP cancelados, cancelar con REP vivos. Hoy simulado no timbra, pero nace mal.
11. **Comisión/meta por fecha creación, no pago.** Crédito cobrado quincena siguiente comisiona retroactivo en periodo ya pagado o nunca en el del cobro; devoluciones reescriben periodos pagados; updateSale edita cualquier venta/antigüedad sin cierre ni auditoría. No hay paid_at en transactions.

## P1 — inconsistencias serias
- **Crédito:** "registrado" = no RFC genérico; cliente sin RFC o duplicado con espacios compra a crédito ilimitado si límite null. Límite sin lock, cliente stale, saldo overdue no cuenta contra límite, due_date pasada. Crédito offline sin prechequeo de límite; payload pay_later inconsistente se coerciona a efectivo. Aprobación pago receivable usa atributo inexistente, puede sobrepagar/autoaprobar.
- **Pagos/caja:** ruta legacy sin tenders marca tarjeta/transferencia/MP pagado sin validar monto/cuenta. Cierre turno suma cash_received (incluye cambio) inflando esperado; cobros receivable efectivo no entran a turno; reembolso siempre efectivo del turno local aunque venta fue tarjeta/otra sucursal. Tarjeta/MP sin referencia obligatoria: conciliación imposible.
- **Reportes no cuentan la misma historia:** dashboard/ventas/utilidad/insights incluyen crédito no pagado, pending_approval y failed/canceladas; comisión/meta solo Paid. Venta a Público domina top clientes dashboard aunque recurrentes la excluyen bien. Fugas sucursal: comisiones, metas settings/API, delivery API, cotizaciones API, CFDI sin scope warehouse. Cajero ve utilidad y metas de todos.
- **Snapshot comisión no inmutable:** reparto blanco usa tasa actual de lista; ventas sin split reportan 2.5% inventado retroactivo; borrar usuario cascadea splits y reatribuye al cajero; commission_amount expuesto por API sin permiso comisiones ni flag.
- **Devolución/exchange en comisión/meta:** proporcional diluida por envío; cambio igual precio descuenta comisión/meta completa sin venta nueva.
- **Transferencias/lotes:** recepción todo o nada sin parcial, lotes no viajan ni se reponen en devolución, kardex recepción con saldos agregado, destino no puede ver detalle si no tiene ambos almacenes, tránsito baja agregado. Lote vencido total vende sin asignación; lote parcial rechaza aunque pivot alcance. API productos edita products.stock directo sin pivot. Producto inactivo vendible por sync/API.
- **Cotizaciones:** aceptada nunca vence, valid_until sin tope, API crea vencida, borrador convierte directo, unit_price 0, descuento no prorratea IVA, createFromCart redondea unitario.
- **Delivery:** API cambia tipo local↔parcel sin recalcular total; datos envío en venta mostrador; ticket impresora red sin datos delivery; totales envío inconsistentes fuera flujo feliz; flag delivery apagado deja reporte/dashboard abiertos.
- **CFDI:** doble factura concurrencia sin unique/lock folio; clave genérica borra factura por rollback en vez de pendiente; PPD sobre venta pagada y crédito real no facturable; devoluciones ignoradas sin nota crédito; RFC genérico en individual, emisor CP Vista Hermosa para Contry; tasa/clave actuales no snapshot venta; global forma 01 fija, fecha incoherente, sin scheduler; autofactura sobrescribe datos fiscales cliente y no envía XML/PDF; PDF sin QR/sello/logo, IVA 16% hardcodeado.
- **White label incompleto:** "Dikasir" visible en login/apariencia/docs API indonesias abiertas; colores marca casi no se aplican (acento en ningún lado), título pestaña hardcodeado; header/footer ticket solo impresión servidor, PDFs con TMHC hardcodeado, logo data:image/png aunque webp/svg; API marca ignora brand_*; logo por outlet no sale en login; no se puede quitar logo/icono.
- **i18n:** inglés incompleto 244 claves solo es (cotizaciones/productos/comisiones), validación backend en español con UI EN, test i18n roto espera indonesio, restos NPWP/wilayah/rupiah/Indonesia, CFDI/autofactura/rentas hardcodeado español. Webhooks Midtrans/Xendit públicos dormidos.
- **WhatsApp:** en compose prod sin gateway/token, función muerta fail-closed; fallback a cuenta global si venta sin outlet contradice fail-closed; cotización marcada enviada al encolar aunque job falle; API settings muestra activo heredado.
- **Lealtad:** puntos sin lock doble canje, se otorgan en crédito no pagado/pending y no se revierten.

## P2 — deuda
Metas sin historial mensual; periodos comisión ventana 8 meses cae a actual en silencio; sin auditoría tasas/reparto/metas; tokens Sanctum abilities viejas 24h; escrituras laterales con flag apagado; referencias restaurante muertas, HR flag sin nada; reparto 33.33×3 deja 0.01%; reportes cargan todo en memoria; tenders duplicados/máx 2; cola offline borra failed a 30 días en silencio; warehousesFor sin asignar devuelve todos en listados; openShift sin lock doble turno; sin anulación de venta; AGENTS.md desactualizado (dine-in/Midtrans/indonesio); icono=favicon forzado; driver PAC typo cae a simulado en silencio.

## Verificado correcto
Checkout transaccional con lock turno/pivot, tenders suman exacto con cuenta por sucursal, traspasos con lock sin doble envío/recepción, client_uuid único con fingerprint, cupón atómico, crédito bloquea Venta a Público genérica en flujo normal, envío local no suma/paquetería sí en línea, lista cliente gana con fallback Menudeo, convertida solo al cobrar en flujo normal, renta lock unidad impide doble por vía normal y daño manda mantenimiento, comisión/meta bases conceptuales y solo Paid, PAC simulado no inventa UUID, global excluye facturadas, WhatsApp sesión por sucursal en tests.

## Orden sugerido de arreglo (dev primero)
1. Devoluciones (cálculo, lock, exchange) + permisos settings/API + tope descuento.
2. Offline sync completo (delivery, carritos huérfanos, cola >50, turno/sucursal/fecha venta, ajuste tenders).
3. Cotización lock/revalidación al cobrar + pivot ausente = 0 + backfill pivots.
4. Base comisión/IVA snapshot al checkout + paid_at + cierre quincena + salesperson validado.
5. Rentas API guarda + cobro a caja/receivable; crédito flag registrado + lock límite.
6. Reportes una sola regla Paid + scope sucursal en todo.
7. CFDI global 01, REP por tasa, estado timbrado, snapshot venta, LugarExpedicion por sucursal — antes de PAC.
8. White label/i18n barrido final.

## Decisiones de Michell
- Crédito: ¿cliente sin RFC puede? ¿límite null = ilimitado o bloqueado? ¿flag crédito autorizado?
- Cotización aceptada: ¿congela precio indefinidamente? ¿borrador convierte directo?
- Descuento máximo por cajero sin aprobación.
- Multi-unidad caja/fracciones: ¿se usan o se prohíben?
- Rentas: ¿overrides precio/depósito son negociación permitida con permiso?
- Reportes: ¿ventas del día = cobradas o vendidas incl. crédito?
