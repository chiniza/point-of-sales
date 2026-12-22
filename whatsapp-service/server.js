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
 * Ninguna sesión arranca sola al iniciar el proceso: se inicia con POST
 * /start (botón Conectar en la UI) o al primer envío de una sesión ya
 * vinculada. Sin sesión vinculada no se envía nada.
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
        return res.status(503).json({ status: false, reason: 'service token not configured' });
    }

    const provided = req.header('X-Service-Token') || '';
    if (!timingSafeEqual(provided, SERVICE_TOKEN)) {
        return res.status(401).json({ status: false, reason: 'unauthorized' });
    }

    return next();
}

app.use(requireServiceToken);

/** @type {Map<string, {client: object|null, qr: string|null, connected: boolean, phone: string|null, starting: boolean}>} */
const sessions = new Map();

function getSession(sessionId) {
    if (!sessions.has(sessionId)) {
        sessions.set(sessionId, {
            client: null,
            qr: null,
            connected: false,
            phone: null,
            starting: false,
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
    };
}

function createClient(sessionId) {
    const s = getSession(sessionId);
    if (s.client) {
        try { s.client.destroy(); } catch (e) { /* ya destruido */ }
    }

    const client = new Client({
        authStrategy: new LocalAuth({
            dataPath: DATA_PATH,
            clientId: localAuthClientId(sessionId),
        }),
        puppeteer: { headless: true, args: ['--no-sandbox'] },
    });
    s.client = client;
    s.starting = true;

    client.on('qr', async (qr) => {
        try { s.qr = await QRCode.toDataURL(qr); } catch (e) { s.qr = null; }
        s.connected = false;
        s.phone = null;
    });

    client.on('ready', () => {
        s.connected = true;
        s.qr = null;
        s.starting = false;
        const info = client.info || {};
        s.phone = info.wid?.user || info.me?.user || null;
        console.log(`[wa:${sessionId}] conectado ${s.phone || ''}`);
    });

    client.on('auth_failure', () => {
        s.connected = false;
        s.phone = null;
        s.qr = null;
        s.starting = false;
        console.error(`[wa:${sessionId}] fallo de autenticación; hay que volver a escanear el QR`);
    });

    client.on('disconnected', (reason) => {
        s.connected = false;
        s.phone = null;
        s.qr = null;
        s.starting = false;
        console.log(`[wa:${sessionId}] desconectado: ${reason || ''}`);
    });

    client.initialize().catch((e) => {
        s.starting = false;
        console.error(`[wa:${sessionId}] no pudo iniciar: ${e.message}`);
    });

    return s;
}

function resolveSessionId(req, res) {
    const raw = (req.body && req.body.session) || req.query.session || DEFAULT_SESSION;
    const sessionId = sanitizeSessionId(raw);
    if (!sessionId) {
        res.status(400).json({ status: false, reason: 'invalid session' });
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
    return res.json({ status: true, message: 'starting', ...publicStatus(sessionId) });
});

app.get('/status', (req, res) => {
    const sessionId = resolveSessionId(req, res);
    if (!sessionId) return;
    return res.json(publicStatus(sessionId));
});

/** Estado de todas las sesiones conocidas/vinculadas (para la lista de sucursales). */
app.get('/sessions', (req, res) => {
    const ids = new Set(sessions.keys());
    try {
        for (const entry of fs.readdirSync(DATA_PATH, { withFileTypes: true })) {
            if (!entry.isDirectory()) continue;
            if (entry.name === 'session') ids.add(DEFAULT_SESSION);
            else if (entry.name.startsWith('session-')) ids.add(entry.name.slice('session-'.length));
        }
    } catch (e) { /* aún no hay carpeta de sesiones */ }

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
        return res.status(400).json({ status: false, reason: 'target and message required' });
    }

    const phone = normalizePhone(target);
    if (!phone) {
        return res.status(400).json({ status: false, reason: 'invalid target phone' });
    }

    const s = getSession(sessionId);
    if (!s.connected || !s.client) {
        // Sesión ya vinculada pero el proceso se reinició: se reconecta sola
        // y Laravel reintenta el envío (cola). Sin vincular, no se activa nada.
        if (!s.starting && hasLinkedSession(sessionId)) {
            createClient(sessionId);
        }
        return res.status(409).json({ status: false, reason: 'not connected', session: sessionId });
    }

    try {
        // getNumberId resuelve el id real (p. ej. el 521 histórico de México)
        // y confirma que el número tiene WhatsApp.
        let chatId = `${phone}@c.us`;
        if (typeof s.client.getNumberId === 'function') {
            const numberId = await s.client.getNumberId(phone);
            if (!numberId) {
                return res.status(422).json({ status: false, reason: 'number not on whatsapp' });
            }
            chatId = numberId._serialized;
        }
        await s.client.sendMessage(chatId, message);
        return res.json({ status: true, session: sessionId, from: s.phone });
    } catch (e) {
        return res.status(500).json({ status: false, reason: e.message });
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
    // Solo se borra la carpeta de ESTA sucursal, nunca las demás.
    fs.rmSync(sessionDir(sessionId), { recursive: true, force: true });
    return res.json({ status: true, session: sessionId });
});

const PORT = process.env.PORT || 3001;
const HOST = process.env.HOST || '127.0.0.1';
app.listen(PORT, HOST, () => console.log(`WA service (multi-sesión por sucursal) running on ${HOST}:${PORT}`));
