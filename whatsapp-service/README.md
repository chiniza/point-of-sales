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
Desconectar una sucursal borra solo su carpeta. Ninguna sesión arranca sola
al iniciar el proceso: se vincula/inicia desde **Configuración > WhatsApp**
eligiendo la sucursal y escaneando su QR con el teléfono de esa sucursal
(WhatsApp > Dispositivos vinculados). Si el proceso se reinicia, una sesión
ya vinculada se reconecta al primer envío (la cola de Laravel reintenta);
una sesión sin vincular nunca se activa sola.

Teléfonos destino: se normalizan a México (10 dígitos → `52` + número;
`521…` viejo → `52…`) y se verifica con `getNumberId` que tengan WhatsApp.

## Arranque

```bash
cd whatsapp-service
npm install
WA_SERVICE_TOKEN=<mismo secreto que en el .env de Laravel> npm start
```

Variables: `PORT` (3001), `HOST` (127.0.0.1), `WA_SERVICE_TOKEN`
(obligatorio; sin él responde 503), `WA_SESSIONS_PATH` (carpeta de sesiones,
por defecto `./session`).

En Laravel (`.env`): `WA_SERVICE_URL=http://localhost:3001` y el mismo
`WA_SERVICE_TOKEN`. La URL también se puede poner por sucursal en la UI si
alguna sucursal corriera su propio servicio; por defecto todas comparten
este proceso y se distinguen por sesión.

## Operación

- **Respalda `session/`**: ahí viven las sesiones vinculadas; perderla obliga
  a re-escanear el QR de cada sucursal. No la subas a git (ya está ignorada).
- Cada sesión es un Chromium: con 2 sucursales son 2 navegadores; vigila RAM.
- Si un número se desconecta (teléfono apagado mucho tiempo, cierre desde el
  teléfono), vuelve a vincularlo desde la UI de esa sucursal.
- Tests de helpers: `npm test`.
