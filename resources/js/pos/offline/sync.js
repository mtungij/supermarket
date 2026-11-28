/**
 * Offline sales synchronisation engine (client side).
 *
 *  - One sync loop per register across ALL tabs: Web Locks API, or an
 *    IndexedDB lease when Web Locks are missing.
 *  - Sequential batches of at most BATCH sales; every state change of a
 *    record (attempts, in-flight, result) is written to IndexedDB before
 *    moving on, so a crash or restart resumes where it stopped. A sale that
 *    was in flight is simply sent again: the server is idempotent per
 *    client_uuid and returns the original result.
 *  - A sale becomes `synced` ONLY when the server's per-sale acknowledgement
 *    names the same client_uuid, says `synced`, carries a server sale number
 *    and the same total. An HTTP 200 alone proves nothing.
 *  - Transient failures back off exponentially (5 s ... 5 min, with jitter).
 *  - The sale payload is never modified; only `status` and `sync` change.
 *  - Triggers (callers): connection back, page load, after a sale, a
 *    timer while anything is due, and the manual "Retry sync" button.
 *    Background Sync is not relied on.
 */
import { transaction, request, allByIndex, put, get, del } from './db';
import { signedFetch, DeviceError } from './device';
import * as D from './decimal';

export const BATCH = 10;
const LEASE_MS = 60_000;

export function backoffMs(attempts) {
    const base = Math.min(300_000, 5_000 * 2 ** Math.min(Math.max(attempts - 1, 0), 6));
    return Math.round(base * (0.75 + Math.random() * 0.5));
}

export function counts(records) {
    const c = { pending: 0, synced: 0, needs_review: 0, rejected: 0 };
    for (const r of records) c[r.status] = (c[r.status] || 0) + 1;
    return c;
}

/** Run fn while holding the register's sync lock; returns {skipped: true} if another tab holds it. */
async function withLock(device, fn) {
    const name = `shoppilot-sync:${device}`;
    if (navigator.locks?.request) {
        return navigator.locks.request(name, { ifAvailable: true }, (lock) => (lock ? fn() : { skipped: true }));
    }
    const key = `lease:${device}`;
    const me = crypto.randomUUID();
    const got = await transaction('registry', 'readwrite', async (s) => {
        const lease = await request(s.registry.get(key));
        if (lease && lease.until > Date.now()) return false;
        s.registry.put({ key, owner: me, until: Date.now() + LEASE_MS });
        return true;
    });
    if (!got) return { skipped: true };
    try { return await fn(); } finally {
        const lease = await get('registry', key).catch(() => null);
        if (lease?.owner === me) await del('registry', key).catch(() => {});
    }
}

/** Update ONLY status/sync of a record (never `sale`), in one transaction. */
async function update(clientUuid, change) {
    return transaction('outbox', 'readwrite', async (s) => {
        const r = await request(s.outbox.get(clientUuid));
        if (!r) return null;
        const next = change(r);
        s.outbox.put({ ...r, status: next.status ?? r.status, sync: { ...r.sync, ...next.sync } });
        return next;
    }, { durability: 'strict' });
}

/** Apply one server result to one record. */
export async function apply(record, result) {
    const now = new Date().toISOString();
    if (!result || result.client_uuid !== record.client_uuid) {
        return update(record.client_uuid, (r) => ({ status: 'pending', sync: { in_flight: false, next_attempt_at: new Date(Date.now() + backoffMs(r.sync.attempts || 1)).toISOString(), last_error: 'no_result' } }));
    }
    if (result.status === 'synced') {
        const s = result.sale;
        // trust but verify the acknowledgement
        if (!s?.sale_number || !s.total || D.cmp(s.total, record.sale.totals.total) !== 0) {
            return update(record.client_uuid, () => ({ status: 'needs_review', sync: { in_flight: false, reasons: [{ code: 'ack_mismatch', message: 'The server acknowledgement does not match this sale.' }], checked_at: now } }));
        }
        return update(record.client_uuid, () => ({ status: 'synced', sync: { in_flight: false, acknowledged_at: now, server: s, reasons: [], last_error: null, submission: result.submission } }));
    }
    if (result.status === 'needs_review' || result.status === 'rejected') {
        return update(record.client_uuid, () => ({ status: result.status, sync: { in_flight: false, reasons: result.reasons || [], submission: result.submission, resolution: result.resolution || null, checked_at: now, last_error: null } }));
    }
    // retryable, unknown, anything else: keep pending and back off
    return update(record.client_uuid, (r) => ({ status: 'pending', sync: {
        in_flight: false, last_error: result.reasons?.[0]?.code || result.status,
        next_attempt_at: new Date(Date.now() + Math.max((result.retry_after || 0) * 1000, backoffMs(r.sync.attempts || 1))).toISOString(),
    } }));
}

async function failBatch(batch, error) {
    for (const r of batch) {
        await update(r.client_uuid, (cur) => ({ status: 'pending', sync: { in_flight: false, last_error: error.code || error.message,
            next_attempt_at: new Date(Date.now() + backoffMs(cur.sync.attempts || 1)).toISOString() } }));
    }
}

/**
 * Send due sales of this register, then refresh the state of sales waiting
 * for a manager. Returns a summary; never throws for network problems.
 */
export async function run(device, { force = false } = {}) {
    if (!device || !navigator.onLine) return { skipped: true, reason: 'offline' };
    return withLock(device.uuid, async () => {
        const summary = { sent: 0, synced: 0, needs_review: 0, rejected: 0, retryable: 0, error: null, contacted: false };
        const all = (await allByIndex('outbox', 'device', device.uuid)).sort((a, b) => a.created_at.localeCompare(b.created_at));
        const now = Date.now();
        const due = all.filter((r) => r.status === 'pending' && (force || !r.sync.next_attempt_at || Date.parse(r.sync.next_attempt_at) <= now));

        for (let i = 0; i < due.length; i += BATCH) {
            const batch = due.slice(i, i + BATCH);
            for (const r of batch) {
                await update(r.client_uuid, (cur) => ({ sync: { in_flight: true, attempts: (cur.sync.attempts || 0) + 1, last_attempt_at: new Date().toISOString() } }));
            }
            let response;
            try {
                response = await signedFetch(device, 'POST', '/pos/offline/sales', { body: { sales: batch.map((r) => ({ sale: r.sale, checksum: r.checksum })) }, timeout: 30_000 });
            } catch (e) {
                await failBatch(batch, e);
                summary.error = e instanceof DeviceError ? e.code : 'network';
                summary.retryable += batch.length;
                await put('registry', { key: `last-sync:${device.uuid}`, at: new Date().toISOString(), summary }).catch(() => {});
                return summary;                                   // stop: the next trigger tries again
            }
            summary.contacted = true;
            const byUuid = new Map((response.results || []).map((x) => [x.client_uuid, x]));
            for (const r of batch) {
                const res = byUuid.get(r.client_uuid);
                const applied = await apply(r, res);
                summary.sent++;
                summary[applied?.status === 'pending' ? 'retryable' : applied?.status] = (summary[applied?.status === 'pending' ? 'retryable' : applied?.status] || 0) + 1;
            }
        }

        // manager decisions reach the till: re-check sales waiting for review
        const waiting = (await allByIndex('outbox', 'device', device.uuid)).filter((r) => r.status === 'needs_review' || (r.status === 'rejected' && !r.sync.resolution));
        for (let i = 0; i < waiting.length; i += 100) {
            const chunk = waiting.slice(i, i + 100);
            try {
                const res = await signedFetch(device, 'POST', '/pos/offline/sales/status', { body: { client_uuids: chunk.map((r) => r.client_uuid) } });
                summary.contacted = true;
                for (const r of chunk) {
                    const x = (res.results || []).find((y) => y.client_uuid === r.client_uuid);
                    if (x && x.status !== 'unknown' && x.status !== 'retryable') await apply(r, x);
                }
            } catch (e) {
                summary.error = summary.error || (e instanceof DeviceError ? e.code : 'network');
                break;
            }
        }
        await put('registry', { key: `last-sync:${device.uuid}`, at: new Date().toISOString(), summary });
        // "last successful sync" = the server answered and nothing failed (a run with nothing to send proves nothing)
        if (!summary.error && summary.contacted) await put('registry', { key: `last-ok-sync:${device.uuid}`, at: new Date().toISOString() });
        return summary;
    });
}

/** Earliest time any pending sale is due again (for the timer). */
export async function nextDue(deviceUuid) {
    const pending = (await allByIndex('outbox', 'device', deviceUuid)).filter((r) => r.status === 'pending');
    if (!pending.length) return null;
    return Math.min(...pending.map((r) => (r.sync.next_attempt_at ? Date.parse(r.sync.next_attempt_at) : Date.now())));
}
