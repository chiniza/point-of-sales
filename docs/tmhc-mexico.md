# Dikasir TMHC — adaptación México (impuestos, moneda, pagos, despliegue)

Cambios del 2026-12-22 sobre Dikasir v3.3.0 para Tienda Médica Health Care.
La traducción al español (`lang/es`, `resources/js/i18n/locales/es.json`) va
por separado.

## IVA 16% incluido (antes PPN 11% exclusivo)

- Default en todo el sistema: `tax_type = inclusive`, `tax_rate = 16.00`.
  El precio de venta ya trae el IVA; el POS desglosa neto e IVA sin sumarlo
  encima. El 0% (medicamentos) sigue configurable por producto; la
  validación permite 0–100.
- Puntos ajustados: `TaxService` (default `16.00`, `calculateLineItem` y
  `calculateTransactionTax` default `inclusive`), `Apps/ProductController`
  (3 defaults), `Api/V1/ProductController`, ambos `SettingController`
  (`tax_default_rate`), `ProductsImport`, `ProductsExport`, fallbacks
  cuando `tax_type` viene nulo (`DineOrderService`, `DineStaffOrderService`,
  `DineBillSettlementService`, `LoyaltyService`) y `FeatureCoverageSeeder`.
- Migraciones `2026_06_22_000007/8/9`: se cambiaron los defaults
  (`exclusive`/`11.00` → `inclusive`/`16.00`) porque es una instalación
  nueva sin desplegar; la BD nace mexicana. Si alguna BD ya corrió esas
  migraciones, este cambio no la afecta: ahí hay que actualizar
  `products.tax_type/tax_rate` y el setting `tax_default_rate` a mano.
- Etiquetas PPN → IVA en backend: ticket térmico (`ThermalPrintService`,
  "IVA incluido"), `JournalExport` ("IVA trasladado"), `TransactionsExport`
  (columna "IVA") y descripciones del setting `tax_default_rate`.

### Ejemplo y redondeo (montos enteros)

Todo el sistema guarda montos como enteros (pesos sin centavos:
`buy_price`/`sell_price` son `bigInteger`, `tax_total` entero).
`TaxService::calculateLineItem` redondea el IVA a peso entero:

- Precio $599 IVA incluido 16% → IVA exacto $82.62, neto exacto $516.38.
- Como se guarda entero: IVA **$83**, neto **$516** (599 − 83). El total
  cobrado no cambia ($599); solo el desglose neto/IVA se redondea al peso.
- Si TMHC necesita desglose a centavos (p. ej. para CFDI), hay que migrar
  los montos a decimales/centavos en todo el sistema, no solo el formato.

## Moneda MXN

- `resources/js/Utils/format.ts`: `IDR` → `MXN`, locale `es-MX`
  (`en` → `en-US`), **0 decimales** porque los montos son pesos enteros
  (ver arriba). `formatCurrency(599)` → `$599`; `150000` → `$150,000`.
- `app/Support/PublicPageSeo.php`: `priceCurrency` → `MXN`.
- Ticket térmico: separadores es-MX (`1,234`, antes `1.234`) y
  `PricingService`: etiquetas `Rp` → `$`.
- `format.test.ts` actualizado a es-MX/MXN.

## Pagos indonesios apagados; WhatsApp por sucursal encendido

No se borró código; nacen desactivados y el POS funciona sin ellos
(efectivo, tarjeta, transferencia, fiado):

- **Midtrans / Xendit / QRIS**: `payment_settings.midtrans_enabled` y
  `xendit_enabled` nacen en `false` (migración + `PaymentSettingSeeder`,
  `default_gateway = cash`). QRIS exige un gateway listo
  (`PaymentSetting::isGatewayReady`: habilitado + llaves), así que tampoco
  aparece. En el compose las llaves van vacías
  (`MIDTRANS_SERVER_KEY`, `XENDIT_SECRET_KEY`, `XENDIT_CALLBACK_TOKEN`).
  Solo se activan si alguien los enciende en Ajustes > Pagos con llaves.
- **WhatsApp**: el servicio Node `whatsapp-service/` sí va en el compose
  de Dokploy como servicio interno `whatsapp` (sin puerto publicado,
  volumen `whatsapp-sessions`); la app usa `WA_SERVICE_URL=http://whatsapp:3001`
  y el mismo `WA_SERVICE_TOKEN` que el servicio (definirlo en Dokploy >
  Environment; default placeholder compartido). `wa_enabled` nace en
  `false` por sucursal: se activa y se vincula el QR de cada sucursal en
  Configuración > WhatsApp. Al arrancar, el servicio reconecta solo las
  sesiones ya vinculadas. Cada sesión conectada es un Chromium
  (~300-600 MB de RAM por sucursal).

## Despliegue en Dokploy sin dominio

- `Dockerfile` multi-stage: Node 22 compila assets (solo cliente; SSR de
  Inertia desactivado porque la imagen no trae runtime Node), Composer
  instala vendor sin dev, y el runtime es PHP 8.3 FPM + nginx supervisados
  junto al queue worker y el scheduler (`schedule:run` cada minuto).
- `docker-compose.dokploy.yml`: pegar en Dokploy como Compose con el repo
  como fuente (necesita el `Dockerfile` y la carpeta `docker/`).
  Publica `${APP_PORT:-8080}:80` para acceso `http://IP:8080`; MySQL 8 sin
  puerto publicado; volúmenes `app-storage` y `mysql-data`; healthchecks
  en ambos servicios (`/up` en la app).
- Antes de desplegar define en Dokploy: `APP_KEY`
  (`echo "base64:$(openssl rand -base64 32)"`; el contenedor no arranca sin
  ella y no debe cambiar después), `APP_URL=http://TU_IP:8080`,
  `DB_PASSWORD` y `MYSQL_ROOT_PASSWORD` fuertes. Los `CAMBIAR_*` del
  compose son placeholders.
- El entrypoint espera MySQL, corre `migrate --force`, siembra los mínimos
  (`DatabaseSeeder`) solo en instalación nueva, hace `storage:link` y
  cachea config/vistas (no `route:cache`: hay rutas con closures).
  Primera visita a `APP_URL` redirige a `/setup` para crear el admin.
- `SESSION_SECURE_COOKIE=false` mientras sea HTTP por IP; al poner dominio
  con HTTPS, cambiar a `true` y actualizar `APP_URL`.

## Remisión vs factura (terminología, orden de Michell 2026-12-22)

- **Remisión** = documento de venta por default: ticket térmico, PDF de
  venta, historial, portal público, WhatsApp, CRM y reportes dicen
  remisión. El campo interno sigue llamándose `transactions.invoice`
  (folio de la remisión) para no romper API/tablas; en la API se aclara
  con `documento: "remision"` donde aplica.
- **Factura** = solo el CFDI 4.0 timbrado o pendiente de timbrar
  (individual, global, REP, autofactura). Nada más se llama factura.

## Facturación CFDI 4.0 (2026-12-22, PAC pendiente)

Módulo construido dejando **solo pendiente el PAC** (contratarlo +
implementar su llamada HTTP): sin credenciales no se timbra nada,
ninguna factura inventa UUID y todas nacen `pendiente_timbrar` con su
XML generado. Al timbrar, el XML + PDF se envían solos al correo del
receptor (`receptor_email`, capturado al facturar/autofacturar; requiere
SMTP en `MAIL_*`, en el compose nace `log` = no envía).

### Qué quedó

- **Datos fiscales del receptor** en `customers`: `rfc`, `razon_social`,
  `regimen_fiscal`, `uso_cfdi`, `codigo_postal_fiscal`, `email_facturacion`.
  Se capturan al facturar una remisión y quedan guardados en el cliente,
  salvo RFC genérico o cliente Venta a Público (nunca se pisan). Se
  valida: RFC, régimen según tipo de persona (moral/física), genérico
  solo 616+S01, usos D solo físicas, CP fiscal, método/forma de pago
  (PUE sin 99, PPD siempre 99) y emisor completo antes de generar.
- **Claves SAT por producto**: `sat_clave_prod_serv` (default `01010101`),
  `sat_clave_unidad` (default `H87` Pieza), `sat_objeto_imp` (default `02`).
  Hay que asignar la clave real por producto antes de timbrar en producción.
- **XML CFDI 4.0 de ingreso** (`CfdiXmlBuilder`): PUE/PPD, forma de pago
  según el ticket (efectivo 01, tarjeta crédito 04, débito 28,
  transferencia 03), desglose IVA 16%/0% **a centavos**
  (`CfdiCalculator`): precio $599 incluido → neto $516.38 + IVA $82.62.
  El total fiscal siempre iguala el total cobrado; descuentos a nivel venta
  se reparten proporcionalmente entre conceptos. El XML va sin
  Sello/Certificado: eso lo agrega el PAC al timbrar.
- **Factura global** del periodo: remisiones pagadas sin facturar a RFC
  genérico `XAXX010101000`, uso `S01`, régimen `616`, nodo
  `InformacionGlobal`, un concepto por remisión y grupo fiscal. La
  periodicidad agrupa su rango real (diario/semanal/quincenal/mensual/
  bimestral con Meses 13-18) y la forma de pago es la de mayor monto.
  Una remisión en global no se factura individual hasta cancelar la
  global (motivo 04); cancelar libera las remisiones.
- **Cancelación** con motivo SAT 01–04 (01 exige UUID sustituto válido).
  Sin timbrar es anulación local (no se le pide nada al PAC, funcione el
  driver que funcione); una timbrada exige PAC. Con REP vivos no se
  cancela la factura relacionada.
- **Complemento de pago (REP)** para facturas PPD **timbradas** (sin UUID
  se rechaza): parcialidades, saldos anterior/pagado/insoluto, desglose
  IVA por tasa (16/8/0), XML `pago20`, forma de pago sin 99 y fecha no
  futura. Cancelar un REP libera el saldo.
- **Autofactura pública** en `/autofactura` y API: folio de la remisión +
  total, plazo desde el cobro configurable (`CFDI_AUTOFACTURA_DIAS`,
  default 30), correo guardado en la factura para enviar XML+PDF al
  timbrar.
- **Driver PAC desacoplado** (`app/Services/Cfdi/Pac/`): `simulado`
  (default, no timbra) y esqueleto `facturapi` / `finkok` /
  `ti_sin_problemas` que sin credenciales reporta el pendiente y con
  credenciales avisa que falta implementar la llamada HTTP del proveedor.
- **UI en español**: menú Facturación CFDI (`/dashboard/cfdi`) con facturar
  venta, global, lista, descargar XML (marcado `-SIN-TIMBRAR` si aplica) y
  PDF (con leyenda "pendiente de timbrar" mientras no haya UUID),
  cancelar, registrar pago REP y reintentar timbrado.
  Permisos nuevos `cfdi-access/create/cancel` (cajero: access+create;
  manager y super-admin: todo).

### Qué falta para conectar el PAC (único pendiente)

1. **Contratar un PAC** y paquete de timbres. Opciones ya contempladas:
   FacturAPI ($299 MXN/mes + $0.60/timbre según precio publicado),
   Finkok, o TI Sin Problemas (el de ERPNext Mexico Compliance).
2. **CSD del emisor**: certificado de sello digital (.cer/.key + contraseña)
   tramitado en el SAT. FacturAPI lo guarda en su panel; Finkok/TI lo piden
   al registrar el emisor. Nunca subirlo al repo.
3. **Variables de entorno en Dokploy** (ya están en el compose, vacías):
   `CFDI_EMISOR_RFC` (obligatorio para facturar), `CFDI_EMISOR_NOMBRE`
   (razón social exacta de la constancia), `CFDI_EMISOR_REGIMEN`,
   `CFDI_LUGAR_EXPEDICION`, `CFDI_PAC_DRIVER=facturapi|finkok|ti_sin_problemas`,
   `CFDI_PAC_SANDBOX=false` en producción y la llave del proveedor
   (`FACTURAPI_API_KEY` o `FINKOK_USERNAME/PASSWORD` o
   `TI_SIN_PROBLEMAS_API_KEY/SECRET`).
4. **Implementar la llamada HTTP** del proveedor elegido en
   `UnconfiguredPacDriver` (timbrar + cancelar) y probar en sandbox:
   el resto del flujo (XML, estados, UUID, XML timbrado, PDF) ya está listo.
5. Asignar claves SAT reales por producto y validar el primer timbre
   contra el validador del SAT antes de producción.

## API REST: todo consumible (2026-12-22)

Base `/api/v1`, JSON `{success, message, data, meta?}`. Auth Sanctum Bearer
(`POST /auth/login`); las abilities del token espejan los permisos Spatie.
Documentación OpenAPI automática con Scramble en `/docs/api`
(`php artisan scramble:export`); incluye todos los endpoints de abajo.

| Área | Endpoints | Ability |
|---|---|---|
| Productos | CRUD `/products` con `sat_clave_prod_serv/unidad/objeto_imp` y `price_list_prices` mapa `{price_list_id: precio\|null}` (null borra; respuesta trae `price_list_prices` + `price_lists[]`). Listas en sí: `/settings/price-lists` + `/items` | `products-*`, `price-lists-*` |
| Clientes | CRUD `/customers` con `price_list_id`, `credit_limit`, datos fiscales (`rfc`, `razon_social`, `regimen_fiscal`, `uso_cfdi`, `codigo_postal_fiscal`, `email_facturacion`); respuesta con `price_list`, `allows_credit`, `outstanding_credit`; filtro `?price_list_id=`, búsqueda por RFC | `customers-*` |
| Cotizaciones | `GET/POST /quotations`, `GET/PUT/DELETE /quotations/{id}`, `PATCH /quotations/{id}/status`, `POST /quotations/{id}/convert` (carga al carrito POS, requiere turno), `POST /quotations/from-cart`, `GET /quotations/{id}/pdf` | `quotations-access/create/update/convert` (delete usa `update`: no existe `quotations-delete`) |
| CFDI | `GET /cfdi`, `GET /cfdi/{id}`, `POST /cfdi` (facturar remisión), `POST /cfdi/global`, `POST /cfdi/{id}/cancel`, `POST /cfdi/{id}/payment` (REP, solo timbrada), `POST /cfdi/{id}/retry-stamp`, `GET /cfdi/{id}/xml\|pdf`, `GET /cfdi/catalogs` (incluye `pac_pendiente`, `emisor_configurado`), `GET /cfdi/pending-transactions` (remisiones sin facturar) | `cfdi-access/create/cancel` |
| Autofactura | `GET/POST /autofactura` pública (sin auth, throttle 20/10 por min), folio de remisión + total | — |
| Comisiones | `GET /reports/commissions?period=YYYY-MM-DD&seller_id=` (quincenal), `PUT /reports/commissions/rates`, `POST /reports/commissions/transactions/{id}` (reparto = 100%). Vendedor al vender: `salesperson_id` opcional en `POST /pos/checkout` y en sync offline; default cajero | `commissions-access/update`, `pos-access` |
| Metas | `GET /settings/target?month=YYYY-MM` (avance por vendedor con IVA incluido, sin envío; meta tal cual configurada), `POST /settings/target` con `{targets:[{id,monthly_sales_target}]}` (acepta legacy `{monthly_sales_target}`) | `dashboard-access` |
| Envíos | Datos de entrega en checkout POS/sync (`order_type=delivery` + `delivery_*`, `recipient_*`, `tracking_number`), `PATCH /transactions/{id}/delivery`, ranking `GET /reports/delivery-destinations?from=&to=` | `pos-access`, `transactions-access`, `reports-access` |
| Crédito | `payment_method=pay_later` en checkout/sync: solo clientes registrados (Venta a Público/eventual → 422) y respeta `credit_limit` (regla en `CheckoutService`, compartida web/API) | `pos-access` |
| Usuarios | `/users` expone y acepta `commission_rate` y `monthly_sales_target` | `users-*` |

La lógica es compartida web/API vía servicios (`QuotationService`,
`CommissionReportService`, `CfdiInvoiceService`, `SellerTargetService`,
`CheckoutService`); no hay reglas duplicadas en controladores.
