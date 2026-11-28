/**
 * Offline PIN credentials on a till (IndexedDB `credentials`, per register + cashier).
 *
 * Record: { k, device, user_id, user_name, credential_uuid, kdf, iterations, salt,
 *           verifier, pepper (non-extractable CryptoKey), failures, locked_until, disabled }
 *
 * - setup(): ONLINE only. The server checks the cashier's account password
 *   on this signed register and returns a one-time pepper; the PIN is checked
 *   against the local policy and never leaves the till.
 * - unlock(): needs the cashier's unexpired grant, an enabled register,
 *   a clock that has not gone backwards, and the right PIN. Failures are
 *   counted persistently (survive restarts) with growing lockouts; the 10th
 *   consecutive failure disables the PIN until it is set again online.
 * - applyAccess(): whenever online, credentials and grants the server no
 *   longer lists are dropped (fail closed). Sales are never touched.
 * - Every unlock / failure / lockout is logged and reported when online.
 */
import { get, put, del, transaction, request, allByIndex } from './db';
import { signedFetch } from './device';
import * as session from './session';
import * as pin from './pin';

const k = (device, user) => `${device}|${user}`;
const CLOCK_SLACK = 5 * 60 * 1000;

export class UnlockError extends Error {
    constructor(code, params = {}) {
        super(code);
        this.code = code;               // wrong_pin | locked | disabled | grant_expired | no_credential | blocked | clock_back | policy
        this.params = params;
    }
}

export const list = (deviceUuid) => allByIndex('credentials', 'device', deviceUuid);
export const forUser = (deviceUuid, userId) => get('credentials', k(deviceUuid, userId)).then((c) => c || null);

/** ONLINE: create (or replace) this cashier's offline PIN on this register. */
export async function setup(device, { password, secret, csrf }) {
    const bad = pin.policy(secret);
    if (bad) throw new UnlockError('policy', { rule: bad });
    const res = await signedFetch(device, 'POST', '/pos/offline/pin', { body: { password }, csrf });
    const pepper = await pin.importPepper(res.pepper);
    const salt = pin.randomSalt();
    const verifier = await pin.verifier(secret, salt, pepper, pin.ITERATIONS);
    const record = {
        k: k(device.uuid, res.credential.user_id), device: device.uuid, user_id: res.credential.user_id, user_name: res.credential.user_name,
        credential_uuid: res.credential.uuid, kdf: pin.KDF, iterations: pin.ITERATIONS, salt, verifier, pepper,
        failures: 0, locked_until: null, disabled: false, created_at: res.credential.created_at,
    };
    await put('credentials', record);
    return record;
}

/** ONLINE: remove this cashier's PIN here (server first, then locally). */
export async function remove(device, userId, csrf) {
    await signedFetch(device, 'DELETE', '/pos/offline/pin', { body: {}, csrf });
    await del('credentials', k(device.uuid, userId));
}

async function log(device, credential, type, failures) {
    await put('unlock_log', { id: crypto.randomUUID(), device: device.uuid, credential_uuid: credential?.credential_uuid || null, type, failures, at: new Date().toISOString() })
        .catch(() => {});
}

/** The device clock must not run backwards past the latest time this till has seen (grant expiry relies on it). */
export async function checkClock(deviceUuid) {
    const key = `clock-hw:${deviceUuid}`;
    const hw = (await get('registry', key))?.at || 0;
    if (Date.now() < hw - CLOCK_SLACK) throw new UnlockError('clock_back');
    if (Date.now() > hw) await put('registry', { key, at: Date.now() });
}

/**
 * Verify a PIN and unlock the till for that cashier.
 * @returns {Promise<object>} the new session
 */
export async function unlock(device, userId, secret) {
    if (device.blocked) throw new UnlockError('blocked');
    const cred = await forUser(device.uuid, userId);
    if (!cred) throw new UnlockError('no_credential');
    if (cred.disabled) throw new UnlockError('disabled');
    if (cred.locked_until && Date.parse(cred.locked_until) > Date.now()) throw new UnlockError('locked', { until: cred.locked_until });
    const grant = await session.grantFor(device.uuid, userId);
    if (!grant || !session.valid(grant)) throw new UnlockError('grant_expired');
    await checkClock(device.uuid);

    const candidate = await pin.verifier(secret, cred.salt, cred.pepper, cred.iterations);

    // decide under one transaction so two tabs cannot both use the same attempt
    const outcome = await transaction('credentials', 'readwrite', async (s) => {
        const cur = await request(s.credentials.get(cred.k));
        if (!cur || cur.credential_uuid !== cred.credential_uuid) return { error: 'no_credential' };
        if (cur.disabled) return { error: 'disabled' };
        if (cur.locked_until && Date.parse(cur.locked_until) > Date.now()) return { error: 'locked', until: cur.locked_until };
        if (pin.same(candidate, cur.verifier)) {
            s.credentials.put({ ...cur, failures: 0, locked_until: null, last_unlock_at: new Date().toISOString() });
            return { ok: true, failures: 0 };
        }
        const failures = (cur.failures || 0) + 1;
        const wait = pin.lockoutAfter(failures);
        const next = wait === 'disabled'
            ? { ...cur, failures, disabled: true, verifier: null, locked_until: null }      // wipe: online reset needed
            : { ...cur, failures, locked_until: wait ? new Date(Date.now() + wait).toISOString() : null };
        s.credentials.put(next);
        return { error: wait === 'disabled' ? 'disabled' : (wait ? 'locked' : 'wrong_pin'), until: next.locked_until, failures };
    });

    if (outcome.ok) {
        await log(device, cred, 'unlocked', 0);
        return session.unlock(device, grant, cred.credential_uuid);
    }
    if (outcome.failures) await log(device, cred, outcome.error === 'disabled' ? 'disabled' : (outcome.error === 'locked' ? 'locked_out' : 'failed'), outcome.failures);
    throw new UnlockError(outcome.error, { until: outcome.until, left: outcome.failures ? Math.max(0, pin.FREE_TRIES - outcome.failures) : undefined });
}

/** Cashiers that could unlock this till offline right now (with why not, when not). */
export async function unlockable(device) {
    const creds = await list(device.uuid);
    return Promise.all(creds.map(async (c) => {
        const grant = await session.grantFor(device.uuid, c.user_id);
        let state = 'ready';
        if (c.disabled) state = 'disabled';
        else if (!grant || !session.valid(grant)) state = 'grant_expired';
        else if (c.locked_until && Date.parse(c.locked_until) > Date.now()) state = 'locked';
        return { user_id: c.user_id, user_name: c.user_name, state, locked_until: c.locked_until, expires_at: grant?.expires_at || null };
    }));
}

/** ONLINE: drop every credential/grant the server no longer lists; report unlock events. */
export async function applyAccess(device) {
    // report what waits on this till (managers see it on the POS devices page; evidence if storage is ever lost)
    const recs = await allByIndex('outbox', 'device', device.uuid);
    const pending = recs.filter((r) => r.status === 'pending');
    const value = pending.reduce((sum, r) => sum + Math.round(Number(r.sale.totals.total) * 100), 0);
    const oldest = pending.map((r) => r.created_at).sort()[0] || '';
    const q = new URLSearchParams({ pending: String(pending.length), value: (value / 100).toFixed(2),
        review: String(recs.filter((r) => r.status === 'needs_review' || r.status === 'rejected').length), oldest });
    const snap = await signedFetch(device, 'GET', `/pos/offline/access?${q}`);
    const keep = new Set(snap.credentials.map((c) => c.uuid));
    const removed = await transaction('credentials', 'readwrite', async (s) => {
        const all = await request(s.credentials.index('device').getAll(device.uuid));
        let n = 0;
        for (const c of all) if (!keep.has(c.credential_uuid)) { s.credentials.delete(c.k); n++; }
        return n;
    });
    await session.prune(device.uuid, snap.grants);
    await uploadLog(device).catch(() => {});
    return { removedCredentials: removed, credentials: snap.credentials.length, grants: snap.grants.length };
}

export async function uploadLog(device) {
    const events = await allByIndex('unlock_log', 'device', device.uuid);
    if (!events.length) return 0;
    await signedFetch(device, 'POST', '/pos/offline/unlock-events', { body: { events: events.slice(0, 200).map(({ id, credential_uuid, type, failures, at }) => ({ id, credential_uuid, type, failures, at })) } });
    await transaction('unlock_log', 'readwrite', (s) => { events.slice(0, 200).forEach((e) => s.unlock_log.delete(e.id)); });
    return events.length;
}

/** Local: forget every credential and grant of a register (re-provisioning). Sales are kept. */
export async function forgetDevice(deviceUuid) {
    await transaction(['credentials', 'grants', 'sessions'], 'readwrite', async (s) => {
        for (const c of await request(s.credentials.index('device').getAll(deviceUuid))) s.credentials.delete(c.k);
        for (const g of await request(s.grants.index('device').getAll(deviceUuid))) s.grants.delete(g.k);
        s.sessions.delete(deviceUuid);
    });
}
