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
 * Normaliza un teléfono a dígitos internacionales (México por defecto):
 *  - 10 dígitos            -> 52 + número
 *  - 52 + 10 dígitos       -> igual
 *  - 521 + 10 dígitos      -> 52 + número (formato viejo de WhatsApp MX)
 *  - 1 + 10 dígitos (EEUU) -> igual
 *  - otro internacional    -> dígitos tal cual (11-15)
 * Devuelve null si no parece un número válido.
 */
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
    normalizePhone,
};
