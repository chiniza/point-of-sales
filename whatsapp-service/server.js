'use strict';

/**
 * Gateway de WhatsApp multi-sesión: UNA cuenta/número/sesión por sucursal.
 *
 * Usa whatsapp-web.js, una librería NO oficial que automatiza WhatsApp Web.
 * Meta puede limitar o bloquear un número por uso automatizado o envíos
 * masivos; úsalo solo para mensajes transaccionales (ticket, cotización,
 * avisos) desde el número de cada sucursal. Ver README.md.
 *
 * Sesiones: Laravel manda `session` = "outlet-{id}" por sucursal, o
 * "default" para la cuenta global/respaldo histórica (carpeta ./session/session,
 * la misma de antes de multi-sucursal: no hay que re-escanear su QR).
 * Cada sesión vive en ./session/session-{id} y se vincula escaneando su QR
 * desde Configuración > WhatsApp eligiendo la sucursal.
 *
 * Al arrancar el proceso se reconectan SOLO las sesiones ya vinculadas
 * (carpetas existentes en WA_SESSIONS_PATH, ej. el volumen de Dokploy tras
 * un redeploy), escalonadas para no disparar la RAM. Una sesión nueva nunca
 * se activa sola: se vincula con POST /start (botón Conectar en la UI) y
 * escaneando su QR. Sin sesión vinculada no se envía nada.
 *
 * GET /health no pide token (healthcheck de Docker/Dokploy); todo lo demás
 * exige X-Service-Token == WA_SERVICE_TOKEN.
 */

const express = require('express');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const { Client, LocalAuth } = require('whatsapp-web.js');
const QRCode = require('qrcode');
const {
    DEFAULT_SESSION,
    sanitizeSessionId,
    sessionDirName,
    localAuthClientId,
    linkedSessionIds,
    chromiumExecutablePath,
    whatsappClientOptions,
    isRetryableStartupError,
    normalizePhone,
} = require('./lib');

const app = express();
app.use(express.json());

const SERVICE_TOKEN = process.env.WA_SERVICE_TOKEN || '';
const DATA_PATH = process.env.WA_SESSIONS_PATH || path.join(__dirname, 'session');

function timingSafeEqual(a, b) {
    const bufA = Buffer.from(String(a));
    const bufB = Buffer.from(String(b));
    if (bufA.length !== bufB.length) return false;
    return crypto.timingSafeEqual(bufA, bufB);
}

function requireServiceToken(req, res, next) {
    if (!SERVICE_TOKEN) {
        return res.status(503).json({
            status: false,
            code: 'token_not_configured',
            reason: 'WA_SERVICE_TOKEN no está configurado en el servicio de WhatsApp: defínelo en Dokploy (el mismo valor en la app y en el servicio whatsapp) y redespliega.',
        });
    }

    const provided = req.header('X-Service-Token') || '';
    if (!timingSafeEqual(provided, SERVICE_TOKEN)) {
        return res.status(401).json({
            status: false,
            code: 'unauthorized',
            reason: 'Token de servicio inválido: WA_SERVICE_TOKEN no coincide entre la app y el servicio de WhatsApp.',
        });
    }

    return next();
}

/** Salud sin token: para el healthcheck del contenedor. No expone sesiones ni números. */
app.get('/health', (req, res) => {
    if (!SERVICE_TOKEN) {
        return res.status(503).json({
            status: false,
            service: 'whatsapp',
            code: 'token_not_configured',
            reason: 'WA_SERVICE_TOKEN no está configurado en el servicio de WhatsApp.',
        });
    }
    return res.json({ status: true, service: 'whatsapp' });
});

app.use(requireServiceToken);

/** @type {Map<string, {client: object|null, qr: string|null, connected: boolean, phone: string|null, starting: boolean, error: string|null}>} */
const sessions = new Map();

function getSession(sessionId) {
    if (!sessions.has(sessionId)) {
        sessions.set(sessionId, {
            client: null,
            qr: null,
            connected: false,
            phone: null,
            starting: false,
            error: null,
        });
    }
    return sessions.get(sessionId);
}

function sessionDir(sessionId) {
    return path.join(DATA_PATH, sessionDirName(sessionId));
}

function hasLinkedSession(sessionId) {
    return fs.existsSync(sessionDir(sessionId));
}

function publicStatus(sessionId) {
    const s = getSession(sessionId);
    return {
        session: sessionId,
        connected: s.connected,
        phone: s.phone,
        qr: s.qr,
        starting: s.starting,
        linked: hasLinkedSession(sessionId),
        error: s.connected ? null : s.error,
    };
}

/** Carpetas de sesiones ya vinculadas en WA_SESSIONS_PATH (volumen persistente). */
function linkedSessionsOnDisk() {
    try {
        const dirNames = fs.readdirSync(DATA_PATH, { withFileTypes: true })
            .filter((entry) => entry.isDirectory())
            .map((entry) => entry.name);
        return linkedSessionIds(dirNames);
    } catch (e) {
        return []; // aún no hay carpeta de sesiones: nada que reconectar
    }
}

function clearStaleChromiumLocks(sessionId) {
    for (const name of ['SingletonLock', 'SingletonCookie', 'SingletonSocket']) {
        try { fs.rmSync(path.join(sessionDir(sessionId), name), { force: true }); } catch (e) {}
    }
}

function watchPaintedQr(sessionId, client) {
    const s = getSession(sessionId);
    let ticks = 0; let lastCode = null;
    const timer = setInterval(async () => {
        ticks++;
        if (s.client !== client || s.connected || !client.pupPage || client.pupPage.isClosed()) { clearInterval(timer); return; }
        try {
            const info = await client.pupPage.evaluate(() => ({
                url: location.href,
                debug: window.Debug?.VERSION ?? null,
                socket: (() => { try { return window.require?.('WAWebSocketModel')?.Socket?.state ?? null; } catch (e) { return null; } })(),
                code: document.querySelector('[data-ref]')?.getAttribute('data-ref') || null,
                canvas: !!document.querySelector('[data-ref] canvas, canvas'),
                text: (document.body?.innerText || '').replace(/\s+/g, ' ').slice(0, 160),
            }));
            if (info.code && info.code !== lastCode) {
                lastCode = info.code;
                s.qr = await QRCode.toDataURL(info.code);
                s.error = null;
                console.log(`[wa:${sessionId}] QR listo (data-ref ${info.url})`);
            } else if (ticks % 15 === 0) {
                console.log(`[wa:${sessionId}] esperando QR url=${info.url} debug=${info.debug} socket=${info.socket} dataRef=${!!info.code} canvas=${info.canvas} texto="${info.text}"`);
            }
        } catch (e) { /* página navegando: siguiente tick */ }
    }, 1000);
    if (timer.unref) timer.unref();
    return timer;
}

function createClient(sessionId, attempt = 0) {
    const s = getSession(sessionId);
    if (s.client) {
        try { s.client.destroy(); } catch (e) { /* ya destruido */ }
    }

    const executablePath = chromiumExecutablePath(process.env);
    if (executablePath && !fs.existsSync(executablePath)) {
        s.error = `No se encontró Chromium en ${executablePath} (CHROMIUM_PATH/PUPPETEER_EXECUTABLE_PATH). Revisa la imagen del servicio whatsapp.`;
        s.client = null;
        s.starting = false;
        console.error(`[wa:${sessionId}] ${s.error}`);
        return s;
    }

    clearStaleChromiumLocks(sessionId);
    const client = new Client({
        ...whatsappClientOptions(process.env),
        authStrategy: new LocalAuth({
            dataPath: DATA_PATH,
            clientId: localAuthClientId(sessionId),
        }),
    });
    s.client = client;
    s.starting = true;
    s.error = null;

    client.on('loading_screen', (percent, message) => console.log(`[wa:${sessionId}] cargando ${percent}% ${message || ''}`));
    client.on('change_state', (state) => console.log(`[wa:${sessionId}] estado ${state}`));
    client.on('authenticated', () => console.log(`[wa:${sessionId}] autenticado`));
    client.on('qr', async (qr) => {
        console.log(`[wa:${sessionId}] QR listo`);
        try { s.qr = await QRCode.toDataURL(qr); } catch (e) { s.qr = null; }
        s.connected = false;
        s.phone = null;
        s.error = null;
    });

    client.on('ready', () => {
        s.connected = true;
        s.qr = null;
        s.starting = false;
        s.error = null;
        const info = client.info || {};
        s.phone = info.wid?.user || info.me?.user || null;
        console.log(`[wa:${sessionId}] conectado ${s.phone || ''}`);
    });

    client.on('auth_failure', () => {
        s.connected = false;
        s.phone = null;
        s.qr = null;
        s.starting = false;
        s.error = 'Falló la autenticación de WhatsApp de esta sucursal: hay que volver a escanear el QR.';
        console.error(`[wa:${sessionId}] fallo de autenticación; hay que volver a escanear el QR`);
    });

    client.on('disconnected', (reason) => {
        s.connected = false;
        s.phone = null;
        s.qr = null;
        s.starting = false;
        s.error = `WhatsApp de esta sucursal se desconectó${reason ? ` (${reason})` : ''}: vuelve a conectarlo y escanea el QR si lo pide.`;
        console.log(`[wa:${sessionId}] desconectado: ${reason || ''}`);
    });

    watchPaintedQr(sessionId, client);
    client.initialize().catch(async (e) => {
        console.error(`[wa:${sessionId}] no pudo iniciar (intento ${attempt + 1}): ${e.message}`);
        if (s.qr && s.client === client) {
            // QR ya pintado/emitiendo: no destruir el Chromium que espera el escaneo.
            s.starting = true; s.error = null;
            console.log(`[wa:${sessionId}] QR activo pese a error de inject; esperando escaneo`);
            return;
        }
        try { await client.destroy(); } catch (err) {}
        if (attempt < 2 && isRetryableStartupError(e)) {
            s.client = null;
            s.starting = true;
            s.error = 'WhatsApp Web tardó en cargar; reintentando conectar esta sucursal…';
            setTimeout(() => createClient(sessionId, attempt + 1), 3000 * (attempt + 1));
            return;
        }
        s.client = null;
        s.starting = false;
        s.error = `No pudo iniciar el navegador de WhatsApp de esta sucursal: ${e.message}. Si persiste, desconecta y vuelve a escanear el QR.`;
    });

    return s;
}

function resolveSessionId(req, res) {
    const raw = (req.body && req.body.session) || req.query.session || DEFAULT_SESSION;
    const sessionId = sanitizeSessionId(raw);
    if (!sessionId) {
        res.status(400).json({ status: false, code: 'invalid_session', reason: 'Sesión de WhatsApp inválida.' });
        return null;
    }
    return sessionId;
}

app.post('/start', (req, res) => {
    const sessionId = resolveSessionId(req, res);
    if (!sessionId) return;
    const s = getSession(sessionId);
    if (s.connected) return res.json({ status: true, message: 'already connected', ...publicStatus(sessionId) });
    if (s.starting) return res.json({ status: true, message: 'already starting', ...publicStatus(sessionId) });
    createClient(sessionId);
    if (!s.starting && !s.connected && s.error) {
        return res.json({ status: false, message: 'could not start', ...publicStatus(sessionId) });
    }
    return res.json({ status: true, message: 'starting', ...publicStatus(sessionId) });
});

app.get('/status', (req, res) => {
    const sessionId = resolveSessionId(req, res);
    if (!sessionId) return;
    return res.json(publicStatus(sessionId));
});

/** Estado de todas las sesiones conocidas/vinculadas (para la lista de sucursales). */
app.get('/sessions', (req, res) => {
    const ids = new Set([...sessions.keys(), ...linkedSessionsOnDisk()]);

    const result = {};
    for (const id of ids) {
        if (sanitizeSessionId(id)) result[id] = publicStatus(id);
    }
    return res.json({ sessions: result });
});

app.post('/send', async (req, res) => {
    const sessionId = resolveSessionId(req, res);
    if (!sessionId) return;

    const { target, message } = req.body || {};
    if (!target || !message) {
        return res.status(400).json({ status: false, code: 'missing_fields', reason: 'Faltan el número destino o el mensaje.' });
    }

    const phone = normalizePhone(target);
    if (!phone) {
        return res.status(400).json({ status: false, code: 'invalid_phone', reason: 'El número destino no es válido.' });
    }

    const s = getSession(sessionId);
    if (!s.connected || !s.client) {
        // Sesión ya vinculada pero el proceso se reinició: se reconecta sola
        // y Laravel reintenta el envío (cola). Sin vincular, no se activa nada.
        if (!s.starting && hasLinkedSession(sessionId)) {
            createClient(sessionId);
        }
        return res.status(409).json({ status: false, code: 'not_connected', reason: s.error || 'El WhatsApp de esta sucursal no está conectado: conéctalo y escanea el QR en Configuración > WhatsApp.', session: sessionId });
    }

    try {
        // getNumberId resuelve el id real (p. ej. el 521 histórico de México)
        // y confirma que el número tiene WhatsApp.
        let chatId = `${phone}@c.us`;
        if (typeof s.client.getNumberId === 'function') {
            const numberId = await s.client.getNumberId(phone);
            if (!numberId) {
                return res.status(422).json({ status: false, code: 'number_not_on_whatsapp', reason: 'Ese número no tiene WhatsApp.' });
            }
            chatId = numberId._serialized;
        }
        await s.client.sendMessage(chatId, message);
        return res.json({ status: true, session: sessionId, from: s.phone });
    } catch (e) {
        return res.status(500).json({ status: false, code: 'send_failed', reason: `No se pudo enviar el WhatsApp: ${e.message}` });
    }
});

app.post('/disconnect', async (req, res) => {
    const sessionId = resolveSessionId(req, res);
    if (!sessionId) return;
    const s = getSession(sessionId);
    try {
        if (s.client) { await s.client.destroy(); }
    } catch (e) { /* seguir con la limpieza de esa sesión */ }
    s.client = null;
    s.connected = false;
    s.phone = null;
    s.qr = null;
    s.starting = false;
    s.error = null;
    // Solo se borra la carpeta de ESTA sucursal, nunca las demás.
    fs.rmSync(sessionDir(sessionId), { recursive: true, force: true });
    return res.json({ status: true, session: sessionId });
});

const PORT = process.env.PORT || 3001;
// En contenedor el compose pone HOST=0.0.0.0 (solo red interna, sin puerto
// publicado); en dev local queda en 127.0.0.1.
const HOST = process.env.HOST || '127.0.0.1';

try {
    fs.mkdirSync(DATA_PATH, { recursive: true });
} catch (e) {
    console.error(`[wa] no se pudo crear la carpeta de sesiones ${DATA_PATH}: ${e.message}. Revisa el volumen whatsapp-sessions y sus permisos.`);
}
if (!SERVICE_TOKEN) {
    console.error('[wa] WA_SERVICE_TOKEN no está configurado: /health y todo el servicio responderán 503 hasta definirlo.');
}
const chromiumPath = chromiumExecutablePath(process.env);
console.log(chromiumPath
    ? `[wa] Chromium del sistema: ${chromiumPath}`
    : '[wa] Sin CHROMIUM_PATH/PUPPETEER_EXECUTABLE_PATH: Puppeteer usará su Chromium descargado (dev local).');

/**
 * Reconecta al arrancar solo las sesiones ya vinculadas (carpeta existente
 * en el volumen), escalonadas: cada una es un Chromium y arrancar todas a
 * la vez dispara la RAM. Las sesiones nuevas NO se activan solas.
 */
function reconnectLinkedSessions() {
    const ids = linkedSessionsOnDisk();
    if (!ids.length) {
        console.log('[wa] sin sesiones vinculadas previas: vincula cada sucursal escaneando su QR en Configuración > WhatsApp.');
        return;
    }
    const delayMs = Number(process.env.WA_RECONNECT_DELAY_MS) || 3000;
    ids.forEach((sessionId, index) => {
        const timer = setTimeout(() => {
            const s = getSession(sessionId);
            if (s.connected || s.starting) return;
            console.log(`[wa:${sessionId}] reconectando sesión ya vinculada…`);
            createClient(sessionId);
        }, index * delayMs);
        if (timer.unref) timer.unref();
    });
}

const server = app.listen(PORT, HOST, () => {
    console.log(`WA service (multi-sesión por sucursal) running on ${HOST}:${PORT}`);
    reconnectLinkedSessions();
});

// Cierre limpio en redeploy: destruir los Chromium para no corromper los
// perfiles de sesión guardados en el volumen.
let shuttingDown = false;
for (const signal of ['SIGTERM', 'SIGINT']) {
    process.on(signal, async () => {
        if (shuttingDown) return;
        shuttingDown = true;
        console.log(`[wa] ${signal}: cerrando sesiones…`);
        server.close();
        await Promise.race([
            Promise.allSettled([...sessions.values()].map((s) => (s.client ? s.client.destroy() : null))),
            new Promise((resolve) => setTimeout(resolve, 10000)),
        ]);
        process.exit(0);
    });
}
