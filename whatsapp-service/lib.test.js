'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const {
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
} = require('./lib');

test('sesión por defecto es la global histórica', () => {
    assert.equal(sanitizeSessionId(undefined), 'default');
    assert.equal(sanitizeSessionId(''), 'default');
    assert.equal(sessionDirName('default'), 'session');
    assert.equal(localAuthClientId('default'), undefined);
});

test('cada sucursal tiene su propia sesión y carpeta', () => {
    assert.equal(sanitizeSessionId('outlet-2'), 'outlet-2');
    assert.equal(sessionDirName('outlet-2'), 'session-outlet-2');
    assert.equal(localAuthClientId('outlet-2'), 'outlet-2');
    assert.notEqual(sessionDirName('outlet-1'), sessionDirName('outlet-2'));
});

test('ids de sesión peligrosos se rechazan (sin path traversal)', () => {
    assert.equal(sanitizeSessionId('../etc'), null);
    assert.equal(sanitizeSessionId('a/b'), null);
    assert.equal(sanitizeSessionId('a b'), null);
    assert.equal(sanitizeSessionId('x'.repeat(65)), null);
});

test('teléfonos de México se normalizan a 52 + 10 dígitos', () => {
    assert.equal(normalizePhone('81 1234 5678'), '528112345678');
    assert.equal(normalizePhone('+52 81 1234 5678'), '528112345678');
    assert.equal(normalizePhone('5218112345678'), '528112345678');
    assert.equal(normalizePhone('528112345678@c.us'), '528112345678');
});

test('teléfonos inválidos devuelven null', () => {
    assert.equal(normalizePhone('123'), null);
    assert.equal(normalizePhone(''), null);
    assert.equal(normalizePhone(null), null);
});

test('al arrancar solo se reconectan sesiones con carpeta existente', () => {
    assert.equal(sessionIdFromDirName('session'), 'default');
    assert.equal(sessionIdFromDirName('session-outlet-2'), 'outlet-2');
    assert.equal(sessionIdFromDirName('.wwebjs_cache'), null);
    assert.equal(sessionIdFromDirName('session-../etc'), null);
    assert.deepEqual(
        linkedSessionIds(['session', 'session-outlet-1', 'session-outlet-2', 'basura', 'session-outlet-1']),
        ['default', 'outlet-1', 'outlet-2'],
    );
    assert.deepEqual(linkedSessionIds([]), []);
});

test('Chromium del sistema: PUPPETEER_EXECUTABLE_PATH manda sobre CHROMIUM_PATH', () => {
    assert.equal(chromiumExecutablePath({}), undefined);
    assert.equal(chromiumExecutablePath({ CHROMIUM_PATH: '/usr/bin/chromium' }), '/usr/bin/chromium');
    assert.equal(
        chromiumExecutablePath({ CHROMIUM_PATH: '/usr/bin/chromium', PUPPETEER_EXECUTABLE_PATH: '/opt/chrome' }),
        '/opt/chrome',
    );
    const options = puppeteerLaunchOptions({ CHROMIUM_PATH: '/usr/bin/chromium' });
    assert.equal(options.executablePath, '/usr/bin/chromium');
    assert.equal(options.headless, true);
    assert.ok(options.args.includes('--no-sandbox'));
    assert.ok(options.args.includes('--disable-dev-shm-usage'));
    assert.equal(puppeteerLaunchOptions({}).executablePath, undefined);
});

test('arranque WhatsApp espera módulos y no usa HTML cacheado viejo', () => {
    const options = whatsappClientOptions({ CHROMIUM_PATH: '/usr/bin/chromium' });
    assert.equal(options.authTimeoutMs, 120000);
    assert.deepEqual(options.webVersionCache, { type: 'none' });
    assert.equal(options.puppeteer.executablePath, '/usr/bin/chromium');
    assert.equal(isRetryableStartupError(new Error("Cannot read properties of null (reading 'Socket')")), true);
    assert.equal(isRetryableStartupError(new Error('token inválido')), false);
});

test('parche QR login WA Web nuevo aplica idempotente', () => {
    const fs = require('fs'); const os = require('os'); const path = require('path');
    const { execFileSync } = require('child_process');
    const src = path.join(__dirname, 'node_modules/whatsapp-web.js/src/Client.js');
    if (!fs.existsSync(src)) return;
    const tmp = path.join(os.tmpdir(), `wwebjs-client-${process.pid}.js`);
    fs.copyFileSync(src, tmp);
    execFileSync(process.execPath, [path.join(__dirname, 'patch-wwebjs.js'), tmp]);
    execFileSync(process.execPath, [path.join(__dirname, 'patch-wwebjs.js'), tmp]);
    execFileSync(process.execPath, ['--check', tmp]);
    const patched = fs.readFileSync(tmp, 'utf8');
    assert.match(patched, /TMHC_WA_LOGIN_QR_PATCH_V2/);
    assert.match(patched, /BackendEventBus/);
    assert.doesNotMatch(patched, /querySelector\('canvas'\)/);
    fs.rmSync(tmp, { force: true });
});
