# Plan: reinstalar Dikasir TMHC limpio en pos.tiendahealthcare.com

Orden de Michell 2026-12-22: plan de todo lo hecho, borrar la instalación
actual y reinstalar en `pos.tiendahealthcare.com`, dentro del proyecto
Healthcare en Dokploy, **sin landing page** (raíz directo al login) y con
**HTTPS**. Este documento es el plan; el borrado se ejecuta después de
aprobarlo.

## 1. Inventario de lo hecho (código en chiniza/point-of-sales, main)

### Base mexicana
- Español es-MX completo (UI, POS, tickets, cortes X/Z, PDFs, ESC/POS,
  correos, errores, exportaciones, setup), `America/Monterrey`, MXN.
- IVA 16% incluido por defecto, 0% por producto. Precios con IVA incluido;
  el POS ya no suma IVA encima (bug corregido).
- Pagos indonesios (Midtrans/Xendit/QRIS) y datos regionales apagados.
- Sin restaurante (`FEATURE_RESTAURANT=false`): POS En tienda / Entrega a
  domicilio. Código dormido, no borrado.
- Temas clásico y Modern, apariencia por usuario persistente.

### Módulos con interruptor (`config/features.php`)
Apagar oculta rutas (404), menú y UI; datos dormidos, nada se borra.

| Flag | TMHC | Qué es |
|---|---|---|
| `FEATURE_CFDI` | true | CFDI 4.0 (ver abajo) |
| `FEATURE_COMMISSIONS` | true | Comisiones por vendedor |
| `FEATURE_QUOTATIONS` | true | Cotizaciones |
| `FEATURE_PRICE_LISTS` | true | Listas de precios |
| `FEATURE_SELLER_TARGETS` | true | Metas por vendedor |
| `FEATURE_DELIVERY_INTEL` | true | Envíos local/paquetería |
| `FEATURE_RENTALS` | true | Rentas de equipo |
| `FEATURE_RESTAURANT` | false | Mesas/cocina/QR |
| `FEATURE_HR` | false | Futuro: empleados, asistencia, horarios, vacaciones, nómina simple |

### CFDI 4.0 (PAC pendiente)
- XML de ingreso, PUE/PPD, formas de pago, descuentos, factura global
  diaria, cancelación motivos 01–04, REP, autofactura pública
  `/autofactura`, UI y permisos en español.
- Driver simulado por defecto: no timbra ni inventa UUID; nace
  `pendiente_timbrar` con XML sin firmar. Esqueletos FacturAPI / Finkok /
  TI Sin Problemas sin llamadas reales.
- Producto con clave SAT producto/servicio, clave unidad, objeto de
  impuesto. Genérica `01010101` avisa y bloquea timbrado real.
- Pendiente: elegir PAC, CSD, timbres, claves SAT reales por producto.

### Ventas / POS
- Venta a Público por defecto (RFC XAXX010101000, PÚBLICO EN GENERAL,
  régimen 616, uso S01, CP 64620), preseleccionado y vuelve tras cada venta.
- Crédito solo a clientes registrados (nunca Venta a Público), límite de
  crédito opcional por cliente, validado en web/API/offline.
- Offline con cola idempotente por `client_uuid`; cada sucursal vende su
  almacén. Buscador acepta tecleo y escáner (Enter agrega y limpia).
- Sucursal/almacén principal único, transferencias entre sucursales,
  stock operativo en `product_warehouse.stock`, agregado sincronizado.
- Ticket impreso/PDF/ESC/POS con datos de envío y desglose IVA.
- Imágenes de producto/logo hasta 10 MB, convertidas a WebP (1600/800 px),
  solo se guarda el WebP.

### Listas de precios
- Menudeo (principal) y Mayoreo sembradas; lista asignable por cliente,
  gana sobre scope/segmento; sin lista = Menudeo.
- Precio por lista en el producto; sin campo precio base duplicado,
  Menudeo sincroniza `sell_price`.
- Cada lista con % comisión propio opcional; en blanco = % del vendedor.

### Comisiones y metas
- 2.5% base configurable por vendedor, **sin IVA y sin envío**, tras
  descuentos; 0% comisiona sobre precio completo.
- % por lista manda; % ajustable por venta; compartida entre vendedores
  con participaciones que suman 100% y marca `commission_is_shared`.
- Solo ventas pagadas; devoluciones descuentan proporcional sin IVA.
- Pago: ventas 1–15 → día 22; 16–fin de mes → día 7 del siguiente.
  Reporte por vendedor con periodo, base, comisión, fecha de pago.
- Metas **por vendedor con IVA incluido** (comisiones sin IVA), avance
  sin envío y menos devoluciones, tarjeta en dashboard como las demás.

### Cotizaciones
- Cliente + lista aplicada, vigencia 15 días, descuento, estados
  borrador/enviada/aceptada/vencida/convertida, PDF español con folio COT,
  convertir a venta con precio bloqueado (convertida solo al cobrar),
  botón Cotizar en POS, WhatsApp/PDF.

### Envíos (inteligencia de entregas)
- Local: recibe, teléfono, calle/número, colonia, municipio, costo
  **registrado pero no sumado** al ticket.
- Paquetería: + estado, CP, costo **sumado**; paquetería y guía pueden
  capturarse después editando la venta.
- Dashboard: ranking de estados, municipios y colonias con conteo
  local/paquetería. Datos salen en el ticket.

### Rentas
- Unidades por serie ligadas a producto/sucursal, tarifas día/semana/mes,
  depósito, cargo por atraso/día, estados disponible/rentado/
  mantenimiento/baja. Folio REN, cliente registrado, devolución entre
  sucursales, atraso y daño contra depósito, contrato PDF con firmas,
  página Rentas, botón POS, resumen dashboard, API.

### Producto / catálogo
- Proveedor en producto (selector + crear rápido), visible en listado,
  API e import/export CSV (columna `proveedor`).
- Import CSV/XLSX en español (acepta encabezados viejos), SAT incluido,
  una fila mala no tumba el lote, existencia cae en almacén principal,
  reimportar actualiza sin duplicar. Catálogo demo TMHC: 84 productos,
  12 en Vista Hermosa, IVA 16% en 77 y 0% en 7, SAT genérica.

### WhatsApp por sucursal
- Cada sucursal con su cuenta/número/sesión; ticket, cotización y avisos
  salen del WhatsApp de la sucursal de la venta. Librería no oficial
  (`whatsapp-web.js`), aviso visible de riesgo de bloqueo. Nada activado
  sin escanear QR.

### API
- Todo consumible por `/api/v1` (Sanctum, abilities = permisos):
  productos SAT + precios por lista + proveedor, clientes lista/límite/
  fiscal, cotizaciones, CFDI, comisiones, metas, envíos/destinos, rentas,
  ventas/crédito. OpenAPI/Scramble en `/docs/api` (182 paths).

### Arreglos de producción ya en código
- Importador no se duplica contra sí mismo; nginx tmp con permisos
  www-data en Dockerfile/entrypoint; cliente sin teléfono/dirección no
  truena; seeders solo en instalación nueva / sin roles; `config:clear`
  (no `config:cache`, Scramble no serializa).

## 2. Estado actual a borrar

- Dokploy proyecto **Dikasir**, servicio compose **dikasir**
  (`dikasir-dikasir-9efbqu`), sin dominio, `http://82.25.84.84:8080`.
- Datos actuales: setup de Michell, turno #1, 84 productos demo con
  existencia 12 en Vista Hermosa, ventas de prueba. **Todo se pierde**
  salvo lo que se respalde en el paso 3.1.
- El código NO se borra: vive en `github.com/chiniza/point-of-sales`
  main y en `~/workspace/dikasir-tmhc`.

## 3. Pasos de reinstalación

### 3.1 Respaldo previo (antes de borrar)
1. Exportar productos, clientes y ventas desde la instalación actual
   (CSV) por si se quiere rescatar algo.
2. Guardar copia de `catalogo-demo-tmhc.csv` (ya en workspace).
3. Anotar variables actuales de Dokploy sin valores secretos en chat.

### 3.2 DNS
1. Crear registro A `pos` → `82.25.84.84` en el DNS de
   tiendahealthcare.com (Cloudflare: proxy apagado o modo Full para que
   Let's Encrypt valide; decidir al ejecutar).
2. Verificar propagación antes de pedir certificado.

### 3.3 Borrar instalación actual
1. En Dokploy proyecto Dikasir: detener y eliminar servicio compose
   **dikasir con sus volúmenes** (`mysql-data`, `app-storage`).
2. Eliminar el proyecto Dikasir vacío.
3. Verificar que el puerto 8080 quedó libre y nada responde ahí.
4. No tocar PrestaShop, Saleor, EverShop, ERPNext ni Pilot.

### 3.4 Crear en proyecto Healthcare
1. En Dokploy, proyecto/empresa **Healthcare** (el base donde vive la
   tienda), crear servicio Compose **pos** (o `dikasir`).
2. Fuente: Git `https://github.com/chiniza/point-of-sales.git`,
   rama `main`, Compose Path `./docker-compose.dokploy.yml`.
3. Dominio: `pos.tiendahealthcare.com`, puerto interno 80 del servicio
   `app`, **HTTPS activado** (Let's Encrypt en Dokploy/Traefik),
   redirección HTTP → HTTPS.
4. No publicar puerto 8080 al exterior si Traefik ya enruta por dominio
   (ajustar `APP_PORT`/ports para que solo Traefik lo alcance).

### 3.5 Variables de entorno (Dokploy Environment, valores nuevos)
- `APP_URL=https://pos.tiendahealthcare.com`
- `APP_KEY` nuevo generado, `DB_PASSWORD` y `MYSQL_ROOT_PASSWORD`
  nuevos y fuertes (no reusar los de la instalación borrada).
- `SESSION_SECURE_COOKIE=true` (con HTTPS; en compose viene `false`
  para IP sin dominio, hay que cambiarlo).
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_TIMEZONE=America/Monterrey`,
  `APP_LOCALE=es`, `AUTH_PUBLIC_REGISTRATION=false`.
- Módulos: `FEATURE_CFDI/COMMISSIONS/QUOTATIONS/PRICE_LISTS/
  SELLER_TARGETS/DELIVERY_INTEL/RENTALS=true`,
  `FEATURE_RESTAURANT/HR=false`.
- CFDI: `CFDI_EMISOR_RFC` (pendiente de Michell),
  `CFDI_EMISOR_NOMBRE=Tienda Médica Health Care`,
  `CFDI_EMISOR_REGIMEN=601`, `CFDI_LUGAR_EXPEDICION=64620`,
  `CFDI_PAC_DRIVER=simulado`, `CFDI_PAC_SANDBOX=true`.
- WhatsApp/pagos indonesios vacíos hasta configurar.

### 3.6 Sin landing: raíz directo a login
- Hoy `/` muestra landing. Cambio en código antes de desplegar:
  raíz redirige a `/login` si no hay sesión y a `/dashboard` si la hay
  (respetando gate de `/setup` en instalación nueva).
- Quitar/ocultar rutas y enlaces de landing y registro público.
- Verificar: `https://pos.tiendahealthcare.com/` → login, sin landing.

### 3.7 Primer arranque y datos iniciales
1. Deploy; entrypoint corre migraciones y seeders mínimos solo en
   instalación nueva. Nunca demo seeder en producción.
2. Abrir `https://pos.tiendahealthcare.com/` → `/setup`: crear admin de
   Michell y tienda Tienda Médica Health Care, modo multi-sucursal.
3. Sucursales: **Vista Hermosa** (Canadá 206, CP 64620, 81 1159 6528,
   principal) y **Contry** (Av. Alfonso Reyes 318, CP 64859,
   81 8349 4793), cada una con su almacén.
4. Verificar sembrados: Venta a Público, listas Menudeo/Mayoreo,
   roles/permisos (super-admin, manager, cashier).
5. Configuración → Tienda/Impresora: logo, datos y formato de ticket.
6. Importar catálogo demo 84 (o catálogo real si Michell lo decide),
   existencia en Vista Hermosa; poner % comisión en Mayoreo y metas
   por vendedor.
7. Usuarios vendedores con su % comisión (2.5% base) y sucursal.

### 3.8 Verificación dentro (no en la puerta)
- HTTPS válido, sin advertencia, HTTP redirige a HTTPS.
- Raíz → login; login → dashboard; sesión persiste (cookie secure).
- POS: Venta a Público default, buscador teclea/escanea, venta de
  prueba con IVA correcto, crédito bloqueado a Venta a Público.
- Producto: precios Menudeo/Mayoreo, proveedor, imagen WebP sube.
- Cotización → PDF → convertir; envío local no suma, paquetería suma;
  ticket con datos de envío; rentas visible; comisiones y metas en
  dashboard; API `/docs/api` responde; contenedores healthy.
- Cerrar pestañas no usadas en la Mac y reportar estado exacto.

## 4. Pendientes que no bloquean reinstalar
- PAC/CSD/timbres y claves SAT reales por producto.
- WhatsApp por sucursal: escanear QR de cada número.
- HR futuro apagado hasta diseñarlo.
- Catálogo real vs demo y existencias reales por sucursal.
