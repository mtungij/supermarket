/**
 * Branch catalogue snapshot for one register (IndexedDB) and the offline
 * lookups the till uses: barcode -> product + unit (same order as the
 * server's BarcodeService::lookup: exact barcode first, then SKU on the
 * base unit), and name/SKU search.
 *
 * A refresh replaces the register's products + barcodes + meta in ONE
 * transaction: a till never sees half a catalogue. Outbox and carts are
 * never touched here.
 */
import { get, transaction, allByIndex, deletePartition, request } from './db';
import { signedFetch } from './device';

export const normalizeCode = (code) => String(code || '').replace(/\s+/g, '').toUpperCase();

export const meta = (deviceUuid) => get('catalogue_meta', deviceUuid).then((m) => m || null);

/** Pull the snapshot (or "unchanged") and store it atomically. */
export async function sync(device) {
    const started = performance.now();
    const current = await meta(device.uuid);
    const since = current?.version ? `?since=${encodeURIComponent(current.version)}` : '';
    const data = await signedFetch(device, 'GET', `/pos/offline/catalogue${since}`);
    const now = new Date().toISOString();

    if (data.unchanged && current) {
        const next = { ...current, synced_at: now, generated_at: data.generated_at, valid_until: data.valid_until, stock_version: data.stock_version };
        if (data.stock_version && data.stock_version !== current.stock_version) {
            // only stock moved (sales, receipts): refresh the stock hints, not the whole catalogue
            const stock = new Map();
            for (let after = 0, guard = 0; after !== null && guard < 1000; guard++) {
                const page = await signedFetch(device, 'GET', `/pos/offline/stock${after ? `?after=${after}` : ''}`, { timeout: 60_000 });
                for (const [id, qty] of page.stock) stock.set(id, qty);
                after = page.next;
            }
            await transaction(['products', 'catalogue_meta'], 'readwrite', async (s) => {
                const rows = await request(s.products.index('device').getAll(device.uuid));
                for (const p of rows) if (stock.has(p.id) && stock.get(p.id) !== p.available) s.products.put({ ...p, available: stock.get(p.id) });
                s.catalogue_meta.put(next);
            });
            return { ...next, changed: true, stockOnly: true };
        }
        await transaction('catalogue_meta', 'readwrite', (s) => { s.catalogue_meta.put(next); });
        return { ...next, changed: false };
    }

    // never store a snapshot for another register/company than the one that asked
    if (data.device?.uuid !== device.uuid || data.company?.uuid !== device.company.uuid || data.branch?.uuid !== device.branch.uuid) {
        throw new Error('Catalogue does not belong to this register.');
    }

    // the server sends the catalogue in pages (bounded memory per request): fetch them all at the same price instant,
    // then replace the local copy in ONE transaction below (a till never sees half a catalogue)
    for (let next = data.next, guard = 0; next && guard < 1000; guard++) {
        const page = await signedFetch(device, 'GET', `/pos/offline/catalogue?after=${next}&at=${encodeURIComponent(data.at)}`, { timeout: 60_000 });
        data.products.push(...page.products);
        data.barcodes.push(...page.barcodes);
        next = page.next;
    }

    const next = {
        device: device.uuid,
        version: data.version,
        stock_version: data.stock_version,
        generated_at: data.generated_at,
        valid_until: data.valid_until,
        synced_at: now,
        products: data.products.length,
        barcodes: data.barcodes.length,
        settings: data.settings,
        payment_methods: data.payment_methods,
        download_ms: Math.round(performance.now() - started),
    };
    const storeStart = performance.now();
    await transaction(['products', 'barcodes', 'catalogue_meta'], 'readwrite', async (s) => {
        await deletePartition(s.products, device.uuid);
        await deletePartition(s.barcodes, device.uuid);
        for (const p of data.products) s.products.put({ ...p, k: `${device.uuid}|${p.id}`, device: device.uuid, search: `${p.name} ${p.sku}`.toLowerCase() });
        for (const b of data.barcodes) s.barcodes.put({ ...b, k: `${device.uuid}|${b.code}`, device: device.uuid });
        s.catalogue_meta.put(next);
    });
    next.store_ms = Math.round(performance.now() - storeStart);
    await transaction('catalogue_meta', 'readwrite', (s) => { s.catalogue_meta.put(next); });
    return { ...next, changed: true };
}

/** In-memory index of one register's catalogue for fast scanning and search. */
export async function load(deviceUuid) {
    const products = await allByIndex('products', 'device', deviceUuid);
    const byId = new Map(products.map((p) => [p.id, p]));
    const bySku = new Map(products.map((p) => [normalizeCode(p.sku), p]));
    const codes = new Map((await allByIndex('barcodes', 'device', deviceUuid)).map((b) => [b.code, b]));
    return new Index(byId, bySku, codes);
}

class Index {
    constructor(byId, bySku, codes) {
        this.byId = byId;
        this.bySku = bySku;
        this.codes = codes;
    }

    get size() { return this.byId.size; }

    /** @returns {{product, unit, barcode}|null} */
    lookup(code) {
        const c = normalizeCode(code);
        if (!c) return null;
        const hit = this.codes.get(c);
        if (hit) {
            const product = this.byId.get(hit.product_id);
            const unit = product?.units.find((u) => u.id === hit.product_unit_id);
            return product && unit ? { product, unit, barcode: c } : null;
        }
        const product = this.bySku.get(c);
        const unit = product?.units.find((u) => u.id === product.base_product_unit_id) || null;
        return product && unit ? { product, unit, barcode: null } : null;
    }

    /** Every typed word must appear (same rule as the online search); exact code first. */
    search(term, limit = 12) {
        const t = String(term || '').trim().toLowerCase().replace(/\s+/g, ' ');
        if (t.length < 2) return [];
        const exact = this.lookup(t);
        const words = t.split(' ');
        // rank into buckets (name starts with the term, a word starts with it, anything else) and only sort
        // the buckets needed to fill `limit`: a broad term matching thousands of products stays fast
        const buckets = [[], [], []];
        for (const p of this.byId.values()) {
            if (!words.every((w) => p.search.includes(w))) continue;
            const name = p.search;                                       // lower-case "name sku"
            buckets[name.startsWith(t) ? 0 : (name.split(' ').some((w) => w.startsWith(words[0])) ? 1 : 2)].push(p);
        }
        const out = exact ? [exact.product] : [];
        for (const b of buckets) {
            if (out.length >= limit) break;
            b.sort((a, c) => (a.name < c.name ? -1 : (a.name > c.name ? 1 : 0)));
            for (const p of b) if (!exact || p.id !== exact.product.id) out.push(p);
        }
        return out.slice(0, limit);
    }
}
