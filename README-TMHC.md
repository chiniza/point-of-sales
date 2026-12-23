# Dikasir TMHC — Tienda Médica Health Care

Fork mexicanizado de Dikasir v3.3.0 (AGPL-3.0) — 2026-12-22.
Español + impuestos + **facturación CFDI 4.0 con PAC pendiente** (sin timbrar).

## Qué cambió

- **Español es-MX por defecto**: `lang/es/` completo (messages, audit, seo,
  setup, pdf/labels) y React `es.json` + `landing-es.json` (100% de claves,
  verificadas contra `en`). Inglés e indonesio quedan como opción.
  `APP_LOCALE=es`, `APP_TIMEZONE=America/Monterrey`.
- **IVA 16% incluido por defecto** (antes PPN 11% exclusivo): el precio ya
  trae IVA y el POS lo desglosa sin sumarlo encima. **0% configurable por
  producto** (medicamentos). Etiquetas PPN → IVA en ticket y reportes.
  Montos enteros en pesos: $599 con IVA 16% se guarda neto $516 / IVA $83
  (total cobrado intacto). Detalle en `docs/tmhc-mexico.md`.
- **Moneda MXN** formato es-MX (`$599`, `$150,000`), 0 decimales.
- **Pagos indonesios apagados**: Midtrans/Xendit/QRIS nacen deshabilitados y
  sin llaves. El POS cobra efectivo/tarjeta/transferencia.
  `RegionSeeder` (regiones de Indonesia) desactivado.
- **WhatsApp por sucursal encendido**: servicio interno `whatsapp` en el
  compose (Node + Chromium, whatsapp-web.js no oficial, sin puerto
  publicado); cada sucursal vincula su número escaneando su QR en
  Configuración > WhatsApp. Sesiones en el volumen `whatsapp-sessions`.

## Instalación en Dokploy (sin dominio)

Servicio ya creado: proyecto **Dikasir**, compose **dikasir**
(App Name `dikasir-dikasir-9efbqu`), sin desplegar, autodeploy desactivado.

1. Sube este código a un repo Git accesible desde Dokploy (el compose usa
   `build: .`, necesita el código fuente, no solo el YAML).
2. En Dokploy > servicio dikasir > **Environment** define:
   - `APP_KEY` → `echo "base64:$(openssl rand -base64 32)"`
   - `APP_URL` → `http://82.25.84.84:8080` (IP:puerto que publiques)
   - `APP_PORT` → `8080` (cámbialo si choca)
   - `DB_PASSWORD` y `MYSQL_ROOT_PASSWORD` → contraseñas fuertes
   - `WA_SERVICE_TOKEN` → secreto compartido app ↔ servicio whatsapp
     (si no lo defines se usa un placeholder conocido: cámbialo)
3. Pega `docker-compose.dokploy.yml` en el servicio y despliega.
   El entrypoint espera MySQL, corre migraciones y, solo en instalación
   nueva, los seeders mínimos. Volúmenes: `app-storage`, `mysql-data`,
   `whatsapp-sessions` (sesiones de WhatsApp por sucursal; no borrarlo).
4. Abre `APP_URL`: redirige a `/setup` para crear el admin y la tienda
   (no hay usuarios por defecto). Elige modo multi-sucursal para
   Vista Hermosa + Contry.

Sin dominio va por HTTP: `SESSION_SECURE_COOKIE=false` ya viene en el
compose. Al poner dominio con HTTPS, cámbialo a `true`.

## Pendientes

- **Conectar el PAC** (único pendiente de facturación): contratar PAC +
  timbres, CSD, `CFDI_EMISOR_RFC` y llave del proveedor en Dokploy, e
  implementar la llamada HTTP del driver elegido. Todo lo demás ya está:
  factura individual/global, REP, cancelación, autofactura en
  `/autofactura`, XML/PDF y envío por correo al timbrar (SMTP en
  `MAIL_*`). El documento de venta por default es la **remisión**;
  factura solo es el CFDI. Detalle en `docs/tmhc-mexico.md`.
- Dominio + HTTPS.
- Cargar catálogo TMHC (84 artículos, IVA 16%/0%) y existencias por sucursal.
- Verificar en vivo: offline/sync, traspasos, ticket térmico, corte de caja.
