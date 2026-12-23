# Gate checklist 13 — 2026-12-23
Dev only. Prod/main intactos. Magic login solo dev.
1 Segunda caja por sucursal: CRUD/turnos/serie propia + scope sucursal web/API.
2 Folios: allocator atómico, bitácora única, siguiente efectivo honesto también payload caja.
3 Upload: raster→WebP fail-closed; logo nuevo se guarda antes de borrar anterior, error conserva logo.
4 Scope roles: fail-closed; cajas/series filtradas por sucursales asignadas.
5 Crédito: límite en ficha obligatorio, nulo bloquea, overdue suma.
6 Doble clic: idempotency_key cliente CxC/CxP, pendientes no duplican, abono idéntico legítimo sin key no se traga, approve ledger monto real.
7 Caja x12: precio pivot/proporcional, EAN caja agrega presentación.
8 Lote vencido/cuarentena invendible FEFO.
9 Impresión: 58/80 por caja; print jobs/copy y físico pendientes verificación.
10 Offline: cola uuid/fingerprint; métodos pago revalidados servidor al sync.
11 WhatsApp: por sucursal fail-closed; QR/opt-in captura pendientes operación.
12 Backup: disco externo S3/B2 cableado env/compose; secretos sin defaults conocidos. Falta credenciales externas + restore drill.
13 Suite dine-in muerta excluida explícita en phpunit; regresión ERP/POS corre.
Búsqueda: acentos/ñ, marca, categoría, EAN pieza/caja, SKU variante.
Pagos servidor: cash/card/transfer/MP según sucursal; CxP solo cash/transfer; transfer exige cuenta si hay cuentas.
Existencias: pantalla por almacén lado a lado + total derivado.
Errores: JSON español success/code/message, 500 sin filtrar y avisa verificar antes reintentar.
Gate listo para redespliegue dev y verificación dentro dev.pos. No listo prod/dinero real sin backup externo, QR WhatsApp, impresora física, PAC/CSD y sí Michell.
