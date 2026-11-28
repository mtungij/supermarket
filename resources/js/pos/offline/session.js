/**
 * Offline cashier sessions on a provisioned till.
 *
 * - `grants` (per cashier): the server-issued, time-limited permission to
 *   sell offline on this register (12 h by default). Obtained ONLINE only.
 * - `sessions` (one per till): who is unlocked right now, and how
 *   (`online` sign-in or offline `pin`). Selling needs an unlocked session
 *   whose grant is still valid.
 *
 * Lock / logout end the unlocked session. A cashier WITH an offline PIN on
 * this till keeps their grant so they can unlock offline later; without a
 * PIN the grant is dropped (and revoked server-side) as before.
 * Pending sales are never touched by any of this.
 */
import { get, put, del, transaction, request } from './db';
import { signedFetch } from './device';

const k = (device, user) => `${device}|${user}`;

export async function current(deviceUuid) {
    const s = await get('sessions', deviceUuid);
    return s && valid(s) ? s : null;
}

export function valid(s) {
    return !!s && new Date(s.expires_at).getTime() > Date.now();
}

/** Online: ask the server for a grant for the signed-in cashier; this also unlocks the till for them. */
export async function start(device, csrf) {
    const { grant } = await signedFetch(device, 'POST', '/pos/offline/session', { body: {}, csrf });
    const now = new Date().toISOString();
    await transaction(['grants', 'sessions'], 'readwrite', (s) => {
        s.grants.put({ k: k(device.uuid, grant.user_id), device: device.uuid, ...grant, stored_at: now });
        s.sessions.put({ device: device.uuid, ...grant, method: 'online', credential_uuid: null, stored_at: now });
    });
    return { device: device.uuid, ...grant, method: 'online', credential_uuid: null };
}

export const grantFor = (deviceUuid, userId) => get('grants', k(deviceUuid, userId)).then((g) => g || null);

/** Unlock with a grant already on the till (after a verified PIN). */
export async function unlock(device, grant, credentialUuid) {
    const session = { device: device.uuid, uuid: grant.uuid, user_id: grant.user_id, user_name: grant.user_name, permissions: grant.permissions,
        issued_at: grant.issued_at, expires_at: grant.expires_at, method: 'pin', credential_uuid: credentialUuid, stored_at: new Date().toISOString() };
    await put('sessions', session);
    return session;
}

/**
 * Lock the till (and, with csrf, tell the server the cashier logged out).
 * The cashier's grant stays only when they hold an offline PIN here.
 */
export async function end(device, csrf, { timeout = 2500 } = {}) {
    const active = await get('sessions', device.uuid);
    await del('sessions', device.uuid);
    if (!csrf) return;                                     // a plain lock keeps everything else
    if (active) {
        const hasPin = !!(await get('credentials', k(device.uuid, active.user_id)));
        if (!hasPin) await del('grants', k(device.uuid, active.user_id));
    }
    if (navigator.onLine) {
        try { await signedFetch(device, 'DELETE', '/pos/offline/session', { body: {}, csrf, timeout }); } catch (_) { /* offline or signed out: the local lock still applies */ }
    }
}

/** Keep only the grants the server still lists; end the session if its grant is gone (fail closed). */
export async function prune(deviceUuid, allowedGrants) {
    const keep = new Set(allowedGrants.map((g) => g.uuid));
    return transaction(['grants', 'sessions'], 'readwrite', async (s) => {
        const all = await request(s.grants.index('device').getAll(deviceUuid));
        let removed = 0;
        for (const g of all) if (!keep.has(g.uuid)) { s.grants.delete(g.k); removed++; }
        const active = await request(s.sessions.get(deviceUuid));
        if (active && !keep.has(active.uuid)) s.sessions.delete(deviceUuid);
        return removed;
    });
}
