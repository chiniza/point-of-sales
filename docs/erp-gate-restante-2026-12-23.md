# Gate ERP restante — 2026-12-23

Dev primero. Producción/main solo con sí explícito de Michell por compuerta. Magic login encendido solo en dev por orden de Michell.

## Verificable sin físico ni credenciales

- Offline: lote parcial (una sincroniza, otra `payment_mismatch`), reintento `duplicate`, corregida sincroniza; referencia MP/terminal entra al fingerprint, tender y ledger.
- Backup: creación en disco privado, hash SHA-256, restore drill con `force` en dev/test, rechazo disco público y rutas fuera de `backups/erp-*.json`. Esto NO prueba backup externo.
- Impresión: bytes ESC/POS puros (init, CP850, corte, pulso cajón), copia marcada `*** COPIA ***` y nunca abre cajón; job idempotente con conflicto si se reutiliza la clave para otro documento. Esto NO prueba impresora física.
- Mercado Pago/terminal manual: referencia validada en tender/venta offline, ledger por cuenta (`mercado_pago`/`terminal`/`bank`/`cash`) y conciliación contra referencias externas (matched/missing/mismatch/unexpected/duplicates). Esto NO prueba cobro real MP ni terminal.
- CFDI: global/REP existentes + PAC fake de contrato solo dev/test con `CFDI_PAC_DRIVER=fake` y `CFDI_PAC_FAKE_ENABLED=true`; UUID determinista marcado fake, prohibido en producción. Simulado sigue sin UUID. Esto NO timbra ante SAT.
- Importación: botón **Simular importación** / `dry_run=true`: reporta crear/actualizar/sin cambio/error y no guarda productos ni descarga imágenes.
- Seguridad/regresión: suite PHP focalizada + completa y npm/typecheck/build según corrida del commit.

## Checklist exacto físico/externo (no declarar hecho sin evidencia)

1. **WhatsApp QR:** escanear QR de Vista Hermosa y Contry con el teléfono de cada sucursal; confirmar estado conectado, enviar mensaje de prueba solo a número autorizado por Michell y verificar recepción/log. No usar números de clientes para prueba.
2. **Bucket externo backup:** crear bucket S3/B2 fuera del VPS, credenciales solo en Dokploy `pos-dev` primero (`BACKUP_DISK` + claves del disco), correr backup, verificar objeto/hash fuera del VPS, restore drill en entorno desechable y registrar fecha/resultado. Repetir en prod solo con sí.
3. **Impresora/cajón:** por caja: modelo, conexión USB/red, IP/puerto si red, papel 58/80, imprimir original, copia (sin cajón), corte, acentos/ñ, apertura cajón solo en venta efectivo original; foto/video o confirmación de Michell por caja.
4. **PAC/CSD:** elegir PAC, contrato/timbres, RFC emisor, razón social, régimen, CP por sucursal, CSD vigente y contraseña en Dokploy (nunca chat/repo), claves SAT reales por producto, timbrar CFDI individual/global/REP en sandbox o primer documento autorizado y validar UUID/XML/PDF/cancelación con contador.
5. **Mercado Pago real:** cuenta, credenciales en Dokploy, cobro real/sandbox según proveedor, webhook público, referencia/fee/neto y conciliación ledger contra liquidación MP.
6. **Terminal tarjeta:** proveedor/modelo por caja, autorización real de prueba, últimos 4, crédito/débito, MSI si aplica, lote/cierre y conciliación contra ledger `terminal`.
7. **Offline físico:** tablet/caja real, cortar red, vender efectivo y no-efectivo según regla aprobada, reconectar, verificar cola, folios, stock, ledger y que no duplique al reintentar.
8. **Datos reales:** personal/roles/PIN por sucursal, fondo fijo por caja, topes aprobación, catálogo con costo/EAN/SAT/lote, inventario apertura firmado, clientes crédito/fiscal, proveedores/CxP, bancos/CLABE, series/folios iniciales.
9. **Sí prod:** Michell aprueba compuerta concreta (piloto/D1/D2), ventana, respaldo previo, rollback y quién opera; recién entonces merge/deploy main/prod y apagar/encender flags según esa aprobación. Magic login nunca en prod sin sí explícito separado.
