# Gateway de WhatsApp por sucursal

Servicio Node que envía mensajes de WhatsApp desde **la cuenta de cada
sucursal** (Vista Hermosa, Contry, …): ticket de venta, cotización y avisos
(recordatorios/campañas) salen del número de la sucursal donde se vendió.

## ⚠️ Librería no oficial — riesgo de bloqueo

Usa [`whatsapp-web.js`](https://github.com/pedroslopez/whatsapp-web.js), que
**no es la API oficial de WhatsApp/Meta**: automatiza WhatsApp Web con un
navegador (Puppeteer/Chromium) como si fuera un dispositivo vinculado.
Consecuencias:

- Meta puede **limitar o bloquear el número** si detecta automatización,
  envíos masivos o mensajes a quien no te tiene en contactos. No hay soporte
  ni apelación garantizada.
- Puede romperse cuando WhatsApp Web cambia (actualizar la librería).
- Úsalo para mensajes transaccionales que el cliente espera (su ticket, su
  cotización, un recordatorio), no para spam/promociones masivas. Para
  volumen o campañas formales, la ruta segura es la **WhatsApp Business
  Platform oficial** (Meta Cloud API / BSP), con plantillas aprobadas y costo
  por conversación.
- Cada sucursal vincula **su propio número**; no compartas una cuenta entre
  sucursales ni uses el número personal de nadie.

## Cómo funciona (multi-sesión)

Un solo proceso, una sesión por sucursal:

| Sesión | Quién | Carpeta |
|---|---|---|
| `default` | Cuenta global/respaldo histórica | `session/session/` (la de siempre, no re-escanear QR) |
| `outlet-{id}` | Cada sucursal | `session/session-outlet-{id}/` |

Laravel manda `session` en cada llamada (`/start`, `/status?session=`,
`/send`, `/disconnect`); sin `session` se usa `default` (compatibilidad).
Desconectar una sucursal borra solo su carpeta. Una sesión nueva se vincula
desde **Configuración > WhatsApp** eligiendo la sucursal y escaneando su QR
con el teléfono de esa sucursal (WhatsApp > Dispositivos vinculados). Al
arrancar el proceso (ej. redeploy en Dokploy) se reconectan solas, una tras
otra, SOLO las sesiones ya vinculadas (carpetas existentes en
`WA_SESSIONS_PATH`); una sesión sin vincular nunca se activa sola.

Teléfonos destino: se normalizan a México (10 dígitos → `52` + número;
`521…` viejo → `52…`) y se verifica con `getNumberId` que tengan WhatsApp.

## Arranque en Dokploy (producción/dev)

Ya viene en `docker-compose.dokploy.yml` como servicio interno `whatsapp`
(imagen de `whatsapp-service/Dockerfile`: Node + Chromium del sistema,
usuario `node`, sin puerto publicado). La app lo alcanza por
`http://whatsapp:3001`. Solo hay que:

1. Definir `WA_SERVICE_TOKEN` en Dokploy > Environment (un secreto largo;
   el compose lo pasa igual a la app y al servicio whatsapp — si no lo
   defines se usa el placeholder compartido
   `CAMBIAR_TOKEN_WHATSAPP_COMPARTIDO`, cámbialo).
2. Desplegar y vincular cada sucursal en **Configuración > WhatsApp**
   escaneando su QR. Las sesiones quedan en el volumen
   `whatsapp-sessions` y se reconectan solas en cada redeploy.

`GET /health` no pide token (healthcheck del contenedor; 503 si falta
`WA_SERVICE_TOKEN`). Todo lo demás exige `X-Service-Token`.

## Arranque local (dev)

```bash
cd whatsapp-service
npm install
WA_SERVICE_TOKEN=<mismo secreto que en el .env de Laravel> npm start
```

Variables: `PORT` (3001), `HOST` (127.0.0.1; en contenedor 0.0.0.0),
`WA_SERVICE_TOKEN` (obligatorio; sin él responde 503),
`WA_SESSIONS_PATH` (carpeta de sesiones, por defecto `./session`; en
Dokploy `/data/sessions`, el volumen), `CHROMIUM_PATH` /
`PUPPETEER_EXECUTABLE_PATH` (Chromium del sistema; sin ellas Puppeteer usa
el suyo descargado), `WA_RECONNECT_DELAY_MS` (pausa entre reconexiones al
arrancar, 3000).

En Laravel (`.env`): `WA_SERVICE_URL=http://localhost:3001` y el mismo
`WA_SERVICE_TOKEN`. La URL también se puede poner por sucursal en la UI si
alguna sucursal corriera su propio servicio; por defecto todas comparten
este proceso y se distinguen por sesión (en Dokploy deja la URL por
sucursal vacía para heredar `http://whatsapp:3001`).

## Operación

- **Respalda las sesiones**: en Dokploy viven en el volumen
  `whatsapp-sessions`; perderlo/borrarlo obliga a re-escanear el QR de cada
  sucursal. En local es `session/` (ignorada en git, no la subas).
- Cada sesión conectada es un Chromium: calcula **~300-600 MB de RAM por
  sucursal** (2 sucursales ≈ 0.6-1.2 GB solo WhatsApp, además de app +
  MySQL). Al arrancar se reconectan escalonadas para no disparar el pico.
- Si un número se desconecta (teléfono apagado mucho tiempo, cierre desde el
  teléfono), vuelve a vincularlo desde la UI de esa sucursal.
- Tests de helpers: `npm test`.
