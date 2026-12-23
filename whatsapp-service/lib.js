'use strict';

/**
 * Helpers puros del gateway de WhatsApp (multi-sesión, una por sucursal).
 *
 * whatsapp-web.js es una librería NO oficial: automatiza WhatsApp Web con un
 * navegador. Meta puede limitar o bloquear el número si detecta uso
 * automatizado/masivo. Cada sucursal debe vincular SU propio número.
 */

const DEFAULT_SESSION = 'default';

/** Id de sesión válido: lo genera Laravel como "outlet-{id}" o "default" (global/respaldo). */
function sanitizeSessionId(value) {
    if (value === undefined || value === null || value === '') {
        return DEFAULT_SESSION;
    }
    const id = String(value);
    return /^[A-Za-z0-9_-]{1,64}$/.test(id) ? id : null;
}

/**
 * Carpeta de sesión dentro de dataPath, igual que whatsapp-web.js LocalAuth:
 * sin clientId -> "session" (instalación histórica/global, se conserva tal
 * cual), con clientId -> "session-{clientId}".
 */
function sessionDirName(sessionId) {
    return sessionId === DEFAULT_SESSION ? 'session' : `session-${sessionId}`;
}

/** clientId para LocalAuth: la sesión global histórica no lleva clientId. */
function localAuthClientId(sessionId) {
    return sessionId === DEFAULT_SESSION ? undefined : sessionId;
}

/**
 * Id de sesión a partir del nombre de su carpeta en WA_SESSIONS_PATH
 * ("session" -> default, "session-outlet-2" -> "outlet-2"). Null si la
 * carpeta no es de una sesión válida (archivos sueltos, .wwebjs_cache, …).
 */
function sessionIdFromDirName(dirName) {
    if (dirName === 'session') return DEFAULT_SESSION;
    if (typeof dirName !== 'string' || !dirName.startsWith('session-')) return null;
    return sanitizeSessionId(dirName.slice('session-'.length));
}

/** Sesiones ya vinculadas según las carpetas existentes (para reconectar al arrancar). */
function linkedSessionIds(dirNames) {
    const ids = [];
    for (const dirName of dirNames || []) {
        const id = sessionIdFromDirName(dirName);
        if (id && !ids.includes(id)) ids.push(id);
    }
    return ids;
}

/**
 * Chromium del sistema (contenedor): PUPPETEER_EXECUTABLE_PATH manda,
 * CHROMIUM_PATH es el alias. Sin ninguna, Puppeteer usa el suyo (dev local).
 */
function chromiumExecutablePath(env = {}) {
    const value = env.PUPPETEER_EXECUTABLE_PATH || env.CHROMIUM_PATH || '';
    return String(value).trim() || undefined;
}

/** Opciones de Puppeteer seguras en contenedor (sin sandbox ni /dev/shm grande). */
function puppeteerLaunchOptions(env = {}) {
    const options = {
        headless: true,
        args: [
            '--no-sandbox',
            '--disable-setuid-sandbox',
            '--disable-dev-shm-usage',
            '--disable-gpu',
            '--no-first-run',
            '--no-zygote',
            '--disable-extensions',
        ],
    };
    const executablePath = chromiumExecutablePath(env);
    if (executablePath) options.executablePath = executablePath;
    return options;
}

/**
 * Normaliza un teléfono a dígitos internacionales (México por defecto):
 *  - 10 dígitos            -> 52 + número
 *  - 52 + 10 dígitos       -> igual
 *  - 521 + 10 dígitos      -> 52 + número (formato viejo de WhatsApp MX)
 *  - 1 + 10 dígitos (EEUU) -> igual
 *  - otro internacional    -> dígitos tal cual (11-15)
 * Devuelve null si no parece un número válido.
 */
function whatsappClientOptions(env = {}) {
    return {
        authTimeoutMs: 120000,
        qrMaxRetries: 5,
        webVersionCache: { type: 'none' },
        puppeteer: puppeteerLaunchOptions(env),
    };
}

function isRetryableStartupError(error) {
    const message = String(error?.message || error || '');
    return /reading ['"]Socket['"]|WAWebSocketModel|auth timeout|ready timeout|Execution context was destroyed|Target closed|Session closed/i.test(message);
}

function normalizePhone(value) {
    if (value === undefined || value === null) return null;
    const raw = String(value).trim();
    if (raw.includes('@c.us')) {
        const digits = raw.split('@')[0].replace(/\D/g, '');
        return digits.length >= 10 ? digits : null;
    }
    let digits = raw.replace(/\D/g, '');
    if (digits.startsWith('00')) digits = digits.slice(2);
    if (digits.length === 10) return `52${digits}`;
    if (digits.length === 13 && digits.startsWith('521')) return `52${digits.slice(3)}`;
    if (digits.length >= 11 && digits.length <= 15) return digits;
    return null;
}

module.exports = {
    DEFAULT_SESSION,
    sanitizeSessionId,
    sessionDirName,
    localAuthClientId,
    sessionIdFromDirName,
    linkedSessionIds,
    chromiumExecutablePath,
    puppeteerLaunchOptions,
    whatsappClientOptions,
    isRetryableStartupError,
    normalizePhone,
};
