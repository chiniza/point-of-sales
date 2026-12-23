'use strict';
/* WA Web 2.3000.1056x: /login, WAWebSocketModel=null y QR pintado data-ref.
   whatsapp-web.js 1.34.8 (npm) espera Socket.state y nunca emite QR.
   Parche idempotente hasta que upstream publique release con el fix. */
const fs = require('fs');
const path = require('path');
const file = process.argv[2] || path.join(__dirname, 'node_modules/whatsapp-web.js/src/Client.js');
let src = fs.readFileSync(file, 'utf8');
if (src.includes('TMHC_WA_LOGIN_QR_PATCH_V2')) { console.log('wwebjs patch already applied'); process.exit(0); }
function replaceOnce(from, to, label) {
  if (!src.includes(from)) throw new Error(`patch anchor missing: ${label}`);
  src = src.replace(from, to);
}
replaceOnce(`.waitForFunction('window.Debug?.VERSION != undefined', {`,
`.waitForFunction(() => window.Debug?.VERSION != undefined || !!document.querySelector('[data-ref]'), {`, 'debug wait');
replaceOnce(`            return window.Debug.VERSION;`,
`            return window.Debug?.VERSION ?? 'login';`, 'version');
replaceOnce(`                    const state =
                        window.require?.('WAWebSocketModel')?.Socket?.state;
                    if (
                        !state ||`,
`                    const state =
                        window.require?.('WAWebSocketModel')?.Socket?.state;
                    // TMHC_WA_LOGIN_QR_PATCH_V2
                    const painted = document.querySelector('[data-ref]');
                    if (!state && painted?.getAttribute('data-ref')) {
                        return { need: true, state: 'UNPAIRED' };
                    }
                    const busState = window.require?.('WAWebBackendEventBus')?.BackendEventBus?.socketState;
                    if (!state && typeof busState === 'string' && !['OPENING','UNLAUNCHED','PAIRING'].includes(busState)) {
                        return { need: busState === 'UNPAIRED' || busState === 'UNPAIRED_IDLE', state: busState };
                    }
                    if (
                        !state ||`, 'auth wait');

const start = src.indexOf('                    await this.pupPage.evaluate(async () => {');
const endMarker = `                    });
                }
            }

            await exposeFunctionIfAbsent(
                this.pupPage,
                'onAuthAppStateChangedEvent',`;
const end = src.indexOf(endMarker, start);
if (start < 0 || end < 0) throw new Error('patch anchor missing: qr evaluate');
const qrBlock = `                    await this.pupPage.evaluate(async () => {
                        let lastCode = null;
                        let paintedSeen = false;
                        const emitCode = (code) => {
                            if (!code || code === lastCode) return;
                            lastCode = code;
                            window.onQRChangedEvent(code);
                        };
                        const emitPaintedQR = () => {
                            const holder = document.querySelector('[data-ref]');
                            const code = holder && holder.getAttribute('data-ref');
                            if (!code) return false;
                            paintedSeen = true;
                            emitCode(code);
                            return true;
                        };
                        const qrObserver = new MutationObserver(() => emitPaintedQR());
                        if (document.body) qrObserver.observe(document.body, {
                            subtree: true, childList: true, attributes: true,
                            attributeFilter: ['data-ref'],
                        });
                        emitPaintedQR();
                        try {
                            const registrationInfo = await window.require('WAWebSignalStoreApi').waSignalStore.getRegistrationInfo();
                            const noiseKeyPair = await window.require('WAWebUserPrefsInfoStore').waNoiseInfo.get();
                            const staticKeyB64 = window.require('WABase64').encodeB64(noiseKeyPair.staticKeyPair.pubKey);
                            const identityKeyB64 = window.require('WABase64').encodeB64(registrationInfo.identityKeyPair.pubKey);
                            const advSecretKey = await window.require('WAWebUserPrefsMultiDevice').getADVSecretKey();
                            const platform = window.require('WAWebCompanionRegClientUtils').DEVICE_PLATFORM;
                            const getQR = (ref) => [ref, staticKeyB64, identityKeyB64, advSecretKey, platform].join(',');
                            const conn = window.require('WAWebConnModel')?.Conn;
                            const onRefChange = (_, ref) => {
                                if (ref == null) return;
                                if (!emitPaintedQR() && !paintedSeen) emitCode(getQR(ref));
                            };
                            if (!emitPaintedQR() && conn?.ref) emitCode(getQR(conn.ref));
                            conn?.on?.('change:ref', onRefChange);
                            const cleanup = () => { qrObserver.disconnect(); conn?.off?.('change:ref', onRefChange); };
                            window.require?.('WAWebSocketModel')?.Socket?.on?.('change:hasSynced', cleanup);
                            window.require?.('WAWebBackendEventBus')?.BackendEventBus?.on?.('open_socket_stream', cleanup);
                        } catch (e) {
                            if (!paintedSeen) console.error('QR legacy fallback failed', e);
                        }
`;
src = src.slice(0, start) + qrBlock + src.slice(end);

replaceOnce(`                        await this.pupPage.evaluate(() => {
                            window.require('WAWebCmd').Cmd.refreshQR();
                        });`,
`                        await this.pupPage.evaluate(() => {
                            const bus = window.require?.('WAWebBackendEventBus')?.BackendEventBus;
                            if (bus && typeof bus.triggerRefreshQR === 'function') return bus.triggerRefreshQR();
                            return window.require('WAWebCmd').Cmd.refreshQR();
                        }).catch(() => {});`, 'refresh qr');
replaceOnce(`            await this.pupPage.evaluate(() => {
                const Socket = window.require('WAWebSocketModel').Socket;
                const Cmd = window.require('WAWebCmd').Cmd;`,
`            await this.pupPage.evaluate(() => {
                const Socket = window.require?.('WAWebSocketModel')?.Socket;
                const Cmd = window.require?.('WAWebCmd')?.Cmd;
                if (!Socket || !Cmd) {
                    const bus = window.require?.('WAWebBackendEventBus')?.BackendEventBus;
                    if (bus && !window._tmhcWaBusListeners) {
                        window._tmhcWaBusListeners = true;
                        bus.on?.('set_socket_state', (st) => window.onAuthAppStateChangedEvent(st?.state || st));
                        bus.on?.('open_socket_stream', () => {
                            try {
                                const cols = window.require?.('WAWebCollections');
                                if (cols && cols.Msg) window.onAppStateHasSyncedEvent();
                            } catch (e) {}
                        });
                    }
                    return;
                }`, 'auth listeners login guard');
fs.writeFileSync(file, src);
console.log('wwebjs login QR patch applied');
