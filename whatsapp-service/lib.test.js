'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const {
    sanitizeSessionId,
    sessionDirName,
    localAuthClientId,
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
