/**
 * IndexedDB for the offline POS (never localStorage).
 *
 * One database per origin, PARTITIONED BY REGISTER: every business record
 * carries `device` (the provisioned pos_devices.uuid, which itself belongs to
 * exactly one company + branch) and is only ever read through that key.
 * Cashier-specific records (session grant, carts) are additionally keyed by
 * user id. Pending sales (outbox) are never deleted by catalogue refreshes,
 * re-provisioning or sign-out.
 *
 * Stores
 *   registry        key -> value         'active' device, clock offset
 *   devices         uuid                  company/branch/name, non-extractable HMAC CryptoKey
 *   sessions        device                current cashier grant on this till (one at a time)
 *   catalogue_meta  device                version, synced_at, counts, settings
 *   products        k = device|id         (index: device)
 *   barcodes        k = device|CODE       (index: device)
 *   carts           k = device|user       phase 2
 *   outbox          client_uuid           phase 2/3 (indexes: device, status)
 *   sync_log        ++id                  (index: device)
 *   -- version 2 (Phase 4) --
 *   grants          k = device|user       every cashier's offline grant on this till (for PIN unlock)
 *   credentials     k = device|user       offline PIN verifier: salt, verifier, NON-extractable pepper key, failures, lockout
 *   unlock_log      id (uuid)             unlock successes/failures waiting to be reported (index: device)
 *
 * Upgrades only ADD stores: existing data (pending sales above all) is never touched.
 */
const NAME = 'shoppilot-pos';
const VERSION = 2;
let dbPromise = null;

export function openDb() {
    if (dbPromise) return dbPromise;
    dbPromise = new Promise((resolve, reject) => {
        if (!('indexedDB' in self)) {
            reject(new Error('IndexedDB is not available in this browser.'));
            return;
        }
        const req = indexedDB.open(NAME, VERSION);
        req.onupgradeneeded = () => {
            const db = req.result;
            const make = (name, opts, indexes = []) => {
                if (db.objectStoreNames.contains(name)) return;          // upgrade: keep what exists
                const store = db.createObjectStore(name, opts);
                indexes.forEach((i) => store.createIndex(i, i));
            };
            make('registry', { keyPath: 'key' });
            make('devices', { keyPath: 'uuid' });
            make('sessions', { keyPath: 'device' });
            make('catalogue_meta', { keyPath: 'device' });
            make('products', { keyPath: 'k' }, ['device']);
            make('barcodes', { keyPath: 'k' }, ['device']);
            make('carts', { keyPath: 'k' }, ['device']);
            make('outbox', { keyPath: 'client_uuid' }, ['device', 'status']);
            make('sync_log', { keyPath: 'id', autoIncrement: true }, ['device']);
            make('grants', { keyPath: 'k' }, ['device']);
            make('credentials', { keyPath: 'k' }, ['device']);
            make('unlock_log', { keyPath: 'id' }, ['device']);
        };
        req.onsuccess = () => {
            req.result.onversionchange = () => req.result.close();
            resolve(req.result);
        };
        req.onerror = () => reject(req.error);
        // another tab still holds the old version: it closes itself (onversionchange) and the upgrade continues
        req.onblocked = () => {};
    });
    dbPromise.catch(() => { dbPromise = null; });
    return dbPromise;
}

const done = (req) => new Promise((resolve, reject) => {
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
});

/**
 * Run fn(stores) in ONE transaction; resolves after commit (all-or-nothing).
 * durability 'strict': resolve only once the data is flushed to disk (completed sales:
 * the browser default 'relaxed' may lose the last commits on power loss).
 */
export async function transaction(names, mode, fn, { durability } = {}) {
    const db = await openDb();
    return new Promise((resolve, reject) => {
        const tx = durability ? db.transaction(names, mode, { durability }) : db.transaction(names, mode);
        const stores = Object.fromEntries((Array.isArray(names) ? names : [names]).map((n) => [n, tx.objectStore(n)]));
        let result;
        Promise.resolve(fn(stores)).then((r) => { result = r; }, (e) => { try { tx.abort(); } catch (_) { /* already finished */ } reject(e); });
        tx.oncomplete = () => resolve(result);
        tx.onerror = () => reject(tx.error);
        tx.onabort = () => reject(tx.error || new Error('Transaction aborted'));
    });
}

export const get = (store, key) => transaction(store, 'readonly', (s) => done(s[store].get(key)));
export const put = (store, value) => transaction(store, 'readwrite', (s) => done(s[store].put(value)));
export const del = (store, key) => transaction(store, 'readwrite', (s) => done(s[store].delete(key)));
export const allByIndex = (store, index, value) => transaction(store, 'readonly', (s) => done(s[store].index(index).getAll(value)));
export const countByIndex = (store, index, value) => transaction(store, 'readonly', (s) => done(s[store].index(index).count(value)));

/** Delete every record of one partition from a store, inside an existing transaction. */
export function deletePartition(store, device) {
    return new Promise((resolve, reject) => {
        const req = store.index('device').openKeyCursor(IDBKeyRange.only(device));
        req.onsuccess = () => {
            const cursor = req.result;
            if (!cursor) { resolve(); return; }
            store.delete(cursor.primaryKey);
            cursor.continue();
        };
        req.onerror = () => reject(req.error);
    });
}

export { done as request };
