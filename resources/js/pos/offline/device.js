/**
 * Provisioned-register identity for this browser.
 *
 * The server's one-time secret is imported as a NON-EXTRACTABLE HMAC
 * CryptoKey and stored in IndexedDB (structured clone keeps it
 * non-extractable); the raw secret is never stored, logged or kept in
 * memory after import. Page scripts can sign with the key but cannot read
 * it, and the server can rotate or revoke it at any time.
 */
import { get, put, transaction, request } from './db';

const enc = new TextEncoder();
const hex = (buf) => [...new Uint8Array(buf)].map((b) => b.toString(16).padStart(2, '0')).join('');
const b64urlToBytes = (s) => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((s.length + 3) % 4)), (c) => c.charCodeAt(0));

export function supported() {
    return 'indexedDB' in self && !!self.crypto?.subtle && 'serviceWorker' in navigator && self.isSecureContext;
}

/** Store the provisioning answer; replaces any previous key for that register. */
export async function saveProvisioning(data, locale) {
    const raw = b64urlToBytes(data.secret);
    const key = await crypto.subtle.importKey('raw', raw, { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
    raw.fill(0);
    const device = {
        uuid: data.device.uuid,
        name: data.device.name,
        receipt_paper_width: data.device.receipt_paper_width,
        company: data.company,
        branch: data.branch,
        provisioned_at: data.provisioned_at,
        provision_no: Number(data.provision_no) || 1,
        locale: locale || 'en',
        key,
    };
    await transaction(['devices', 'registry', 'sessions', 'credentials', 'grants'], 'readwrite', async (s) => {
        s.devices.put(device);
        s.registry.put({ key: 'active', device: device.uuid });
        // the server revoked this register's grants and offline PINs: forget them here too (sales are kept)
        s.sessions.delete(device.uuid);
        for (const c of await request(s.credentials.index('device').getAll(device.uuid))) s.credentials.delete(c.k);
        for (const g of await request(s.grants.index('device').getAll(device.uuid))) s.grants.delete(g.k);
    });
    return device;
}

export async function activeDevice() {
    const active = await get('registry', 'active');
    return active ? (await get('devices', active.device)) || null : null;
}

export const deviceByUuid = (uuid) => get('devices', uuid).then((d) => d || null);

export async function setLocale(uuid, locale) {
    await transaction('devices', 'readwrite', async (s) => {
        const d = await request(s.devices.get(uuid));
        if (d && d.locale !== locale) s.devices.put({ ...d, locale });
    });
}

async function clockOffset() {
    return (await get('registry', 'clock'))?.offset || 0;
}

/** Remember server time - local time from any signed response. */
async function learnClock(response) {
    const server = Number(response.headers.get('X-Server-Time'));
    if (server > 0) await put('registry', { key: 'clock', offset: server - Math.floor(Date.now() / 1000), at: Date.now() });
}

export async function sha256Hex(text) {
    return hex(await crypto.subtle.digest('SHA-256', enc.encode(text)));
}

/**
 * fetch() signed with the register key. Throws DeviceError with the
 * server's code (device_revoked, signature_invalid, branch_mismatch, ...).
 * One automatic retry after a clock correction.
 */
export async function signedFetch(device, method, url, { body = null, csrf = null, timeout = 15000 } = {}, retried = false) {
    const u = new URL(url, location.origin);
    const uri = u.pathname + u.search;
    const payload = body === null ? '' : JSON.stringify(body);
    const ts = String(Math.floor(Date.now() / 1000) + (await clockOffset()));
    const nonce = hex(crypto.getRandomValues(new Uint8Array(16)));          // never reused: the server refuses replays
    const signature = hex(await crypto.subtle.sign('HMAC', device.key, enc.encode(`${method.toUpperCase()}\n${uri}\n${ts}\n${nonce}\n${await sha256Hex(payload)}`)));

    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeout);
    let response;
    try {
        response = await fetch(u, {
            method,
            credentials: 'same-origin',
            cache: 'no-store',
            signal: controller.signal,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Pos-Device': device.uuid,
                'X-Pos-Timestamp': ts,
                'X-Pos-Signature': signature,
                'X-Pos-Nonce': nonce,
                ...(payload ? { 'Content-Type': 'application/json' } : {}),
                ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
            },
            body: payload || undefined,
        });
    } catch (e) {
        throw new DeviceError(e.name === 'AbortError' ? 'timeout' : 'network', e.message);
    } finally {
        clearTimeout(timer);
    }
    await learnClock(response);

    if (response.ok) return response.json();
    let data = {};
    try { data = await response.json(); } catch (_) { /* not JSON */ }
    if ((data.code === 'clock_skew' || data.code === 'replayed') && !retried) return signedFetch(device, method, url, { body, csrf, timeout }, true);
    if (response.status === 401 && !data.code) throw new DeviceError('signed_out', data.message || 'Signed out');
    // the signed-in person may not do this (deactivated, no POS rights): someone else must sign in
    if (response.status === 403 && !data.code) throw new DeviceError('forbidden', data.message || 'Forbidden', 403);
    if (response.status === 419) throw new DeviceError('session_expired', 'Page expired');
    throw new DeviceError(data.code || `http_${response.status}`, data.message || response.statusText, response.status);
}

export class DeviceError extends Error {
    constructor(code, message, status = 0) {
        super(message);
        this.code = code;
        this.status = status;
    }

    /** The register itself can no longer be used offline (keep its pending sales!). */
    get blocksDevice() {
        return ['device_revoked', 'device_unknown', 'signature_invalid'].includes(this.code);
    }
}

/** Mark a register as blocked locally (revoked / re-provisioned elsewhere). Data is kept. */
export async function markBlocked(uuid, code) {
    await transaction('devices', 'readwrite', async (s) => {
        const d = await request(s.devices.get(uuid));
        if (d) s.devices.put({ ...d, blocked: code, blocked_at: new Date().toISOString() });
    });
}

export async function clearBlocked(uuid) {
    await transaction('devices', 'readwrite', async (s) => {
        const d = await request(s.devices.get(uuid));
        if (d && d.blocked) { const { blocked, blocked_at, ...rest } = d; s.devices.put(rest); }
    });
}
