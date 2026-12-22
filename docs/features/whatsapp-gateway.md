# WhatsApp por sucursal

Cada sucursal tiene **su propia cuenta, número y sesión de WhatsApp**. El
ticket de venta, la cotización y los avisos (recordatorios de cuentas por
cobrar y campañas CRM) salen del WhatsApp de la sucursal donde se vendió o
cotizó. Si esa sucursal no tiene su cuenta activa/vinculada, **no** se envía
desde otra sucursal ni desde la cuenta global: se avisa el motivo.

> ⚠️ **Librería no oficial.** Se usa `whatsapp-web.js`, que no es la API
> oficial de WhatsApp/Meta: automatiza WhatsApp Web como dispositivo
> vinculado. Meta puede limitar o bloquear el número por uso automatizado o
> envíos masivos. Úsalo solo para mensajes que el cliente espera (ticket,
> cotización, avisos), no para promociones masivas. La ruta segura para
> volumen es la WhatsApp Business Platform oficial (Meta Cloud API / BSP).
> Detalle operativo: `whatsapp-service/README.md`.

## Cómo funciona

```
Laravel ──HTTP (session=outlet-{id})──> whatsapp-service (Node, multi-sesión)
                                              ├─ session/session/            cuenta global/respaldo ("default")
                                              ├─ session/session-outlet-1/   sucursal 1
                                              └─ session/session-outlet-2/   sucursal 2
```

- Un solo proceso Node atiende todas las sucursales; cada sesión es un
  Chromium (vigila RAM) y se vincula escaneando su QR.
- Configuración por sucursal en `settings` con `outlet_id`: `wa_enabled`,
  `wa_phone`, `wa_service_url` (vacío = `WA_SERVICE_URL` general),
  `wa_auto_invoice` (ticket), `wa_auto_quotation` (cotización),
  `wa_auto_reminder` (avisos), `wa_session_id` (`default` en la sucursal
  principal migrada, `outlet-{id}` en las demás).
- La migración `2026_12_22_000100_whatsapp_por_sucursal` copia la cuenta
  global existente a la sucursal principal conservando la sesión histórica
  (sin re-escanear QR) y deja la global como respaldo. Es idempotente y no
  activa nada en las demás sucursales.
- Teléfonos destino se normalizan a México (10 dígitos → `52` + número).
- Envíos en cola (`SendWhatsAppMessage` con `outletId`): si la sesión está
  reconectando, la cola reintenta; si la sucursal está apagada, no envía.

## Configurar cada sucursal

1. Arranca el servicio: `cd whatsapp-service && npm install && WA_SERVICE_TOKEN=<secreto> npm start`
   (mismo `WA_SERVICE_TOKEN` y `WA_SERVICE_URL` en el `.env` de Laravel).
2. En el POS: **Configuración > WhatsApp**, elige la sucursal (Vista
   Hermosa, Contry, …).
3. Escribe el número de WhatsApp de esa sucursal, activa la cuenta y los
   envíos automáticos que quieras, y guarda.
4. **Conectar WhatsApp** y escanea el QR con el teléfono de ESA sucursal
   (WhatsApp > Dispositivos vinculados > Nuevo dispositivo). Si el número
   conectado no coincide con el configurado, la pantalla avisa.
5. Repite por cada sucursal. Prueba con "Enviar mensaje de prueba desde
   esta sucursal".

Desconectar borra solo la sesión de esa sucursal.

## Qué sale de cada sucursal

| Mensaje | Origen | Automático | Manual |
|---------|--------|-----------|--------|
| Ticket | Almacén de la venta | `wa_auto_invoice` al vender (pagado o a crédito) | Botón WhatsApp en historial de transacciones |
| Cotización | Almacén que cotizó | `wa_auto_quotation` al crearla | Botón "Enviar por WhatsApp" en Cotizaciones |
| Aviso CxC | Almacén de la venta origen | `wa_auto_reminder` en recordatorios programados (una campaña por sucursal) | Botón en detalle de cuenta por cobrar |
| Campaña CRM | `outlet_id` de la campaña | Al procesar, si esa sucursal está activa y conectada | Link `wa.me` al cliente como respaldo |

## Endpoint Node Service

Todos piden header `X-Service-Token` y aceptan `session`
(`outlet-{id}` o `default` sin sesión = global/respaldo).

| Endpoint | Método | Descripción |
|----------|--------|-------------|
| `/start` | POST | Inicia la sesión de la sucursal y genera QR |
| `/status?session=` | GET | `{connected, phone, qr, starting, linked, session}` |
| `/sessions` | GET | Estado de todas las sesiones |
| `/send` | POST | `{session, target, message}` |
| `/disconnect` | POST | Borra solo la sesión indicada |

## Permisos

- `whatsapp-settings-access` — ver configuración
- `whatsapp-settings-update` — configurar, conectar/desconectar, prueba
- Envío manual: `transactions-access` (ticket), `quotations-update`
  (cotización), `receivables-access` (aviso), siempre con acceso a la
  sucursal de la venta.

## Notas técnicas

- Requiere Chromium en el servidor (Puppeteer de whatsapp-web.js) y queue
  worker + scheduler de Laravel para envíos/recordatorios.
- Respalda `whatsapp-service/session/`: perderla obliga a re-escanear el QR
  de cada sucursal. Está fuera de git.
- Ninguna sesión arranca sola al iniciar el proceso; una ya vinculada se
  reconecta al primer envío. Sin vincular, no se envía nada.
- La API REST (`/api/v1/settings/whatsapp`) sigue operando sobre la sucursal
  activa y comparte la misma resolución de sesión por sucursal.
