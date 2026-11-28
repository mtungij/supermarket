/**
 * Completed offline sales (IndexedDB `outbox`), kept until the server
 * durably acknowledges them (Phase 3). Never edited, never deleted by the
 * till: no code path here updates `sale`, and nothing removes records.
 *
 * Record = {
 *   client_uuid, device, status: 'pending' | (phase 3: 'synced' | 'needs_review' | 'rejected'),
 *   sale:     the immutable payload (schema 1, see OfflineSalePayload.php),
 *   checksum: sha256 of the payload, checked before display and sync,
 *   created_at, sync: { attempts, last_error, acknowledged_at, server_sale_number }
 * }
 *
 * Saving is ONE IndexedDB transaction (outbox add + cart delete). The UI only
 * reports success after the transaction has committed. The cart's
 * client_uuid is the key, so a double submission cannot create two sales.
 */
import { transaction, request, allByIndex, get } from './db';
import { sha256Hex } from './device';
import { checkClock } from './credentials';
import * as D from './decimal';

export const SCHEMA = 1;

export class StorageError extends Error {
    constructor(code, cause) {
        super(cause?.message || code);
        this.code = code;                     // storage_full | storage_failed | session_expired | invalid_cart | no_cash_method
        this.cause = cause;
    }
}

const classify = (e) => (e instanceof StorageError ? e
    : new StorageError(e?.name === 'QuotaExceededError' || /quota/i.test(e?.message || '') ? 'storage_full' : 'storage_failed', e));

/** Reserve the next local sequence number (gaps are possible and harmless). */
async function nextSequence(device) {
    return transaction('registry', 'readwrite', async (s) => {
        const row = await request(s.registry.get(`seq:${device}`));
        const seq = (row?.value || 0) + 1;
        s.registry.put({ key: `seq:${device}`, value: seq });
        return seq;
    });
}

/** OFF-<register>-<set-up no.>-<sequence>: unique per register even after it is set up again on another browser. */
export const localRef = (device, seq) => `OFF-${device.uuid.replace(/-/g, '').slice(-4).toUpperCase()}-${device.provision_no || 1}-${String(seq).padStart(6, '0')}`;

/**
 * Freeze the computed cart into a pending sale.
 * @returns {Promise<{record, duplicate: boolean}>}
 */
export async function complete({ device, session, cart, computed, meta, payment, clockOffset = 0 }) {
    if (!session || new Date(session.expires_at).getTime() <= Date.now() || session.user_id !== cart.user_id) throw new StorageError('session_expired');
    try { await checkClock(device.uuid); } catch (_) { throw new StorageError('clock_back'); }
    if (!computed.valid) throw new StorageError('invalid_cart');
    const method = meta.payment_methods?.[0];
    if (!method) throw new StorageError('no_cash_method');

    // double submission: the sale may already be saved
    const existing = await get('outbox', cart.client_uuid).catch(() => null);
    if (existing) return { record: existing, duplicate: true };

    let seq;
    try { seq = await nextSequence(device.uuid); } catch (e) { throw classify(e); }
    const now = new Date();
    const sale = {
        schema: SCHEMA,
        client_uuid: cart.client_uuid,
        local_ref: localRef(device, seq),
        device_uuid: device.uuid,
        device_name: device.name,
        company_uuid: device.company.uuid,
        company_name: device.company.name,
        branch_uuid: device.branch.uuid,
        branch_name: device.branch.name,
        grant_uuid: session.uuid,
        cashier_id: session.user_id,
        cashier_name: session.user_name,
        created_at: now.toISOString(),
        clock_offset_s: clockOffset,
        catalogue_version: meta.version,
        catalogue_generated_at: meta.generated_at,
        currency: meta.settings.currency,
        prices_include_tax: !!meta.settings.prices_include_tax,
        lines: computed.lines.map((l) => ({
            product_id: l.product.id,
            product_unit_id: l.unit.id,
            barcode: l.barcode || null,
            name: l.product.name,
            sku: l.product.sku,
            unit_name: l.unit.name,
            factor: l.unit.factor,
            quantity: l.quantity_n,
            quantity_base: l.quantity_base,
            unit_price: l.unit.price,
            price_source: l.unit.price_source,
            product_price_id: l.unit.product_price_id ?? null,
            tax_class: l.product.tax_class,
            tax_rate: l.product.tax_rate,
            discount: l.money.discount,
            gross: l.money.gross,
            tax: l.money.tax,
            net: l.money.net,
            total: l.money.total,
            stock_warning: !!l.stock_warning,
        })),
        totals: computed.totals,
        payment: { payment_method_id: method.id, method_name: method.name, method_type: 'cash', tendered: payment.tendered, change: payment.change, amount: payment.amount },
        // how the till was unlocked: the server re-checks a PIN credential at the sale time (Phase 4)
        auth: { method: session.method === 'pin' ? 'pin' : 'online', credential_uuid: session.method === 'pin' ? session.credential_uuid : null },
    };
    const record = {
        client_uuid: sale.client_uuid,
        device: device.uuid,
        status: 'pending',
        sale,
        checksum: await sha256Hex(JSON.stringify(sale)),
        created_at: sale.created_at,
        sync: { attempts: 0, last_error: null, acknowledged_at: null, server_sale_number: null },
    };

    try {
        await transaction(['outbox', 'carts'], 'readwrite', (s) => {
            s.outbox.add(record);            // add (not put): an existing client_uuid aborts the whole transaction
            s.carts.delete(cart.k);
        }, { durability: 'strict' });       // flushed to disk before the till reports the sale as saved
    } catch (e) {
        if (e?.name === 'ConstraintError') {
            const saved = await get('outbox', cart.client_uuid);
            if (saved) return { record: saved, duplicate: true };
        }
        throw classify(e);
    }
    // read back: success is reported only for a record that is really there
    const saved = await get('outbox', record.client_uuid);
    if (!saved || saved.checksum !== record.checksum) throw new StorageError('storage_failed');
    return { record: saved, duplicate: false };
}

export async function list(device) {
    return (await allByIndex('outbox', 'device', device)).sort((a, b) => b.created_at.localeCompare(a.created_at));
}

/**
 * Base quantity per product that the last catalogue snapshot does not yet
 * reflect: every offline sale except synced ones the server recorded BEFORE
 * the snapshot was generated, and closed sales whose goods came back.
 */
export function pendingBase(records, snapshotGeneratedAt = null) {
    const m = new Map();
    const snap = snapshotGeneratedAt ? Date.parse(snapshotGeneratedAt) : null;
    for (const r of records) {
        const recorded = r.sync?.server?.recorded_at ? Date.parse(r.sync.server.recorded_at) : null;
        if (r.status === 'synced' && (snap === null || (recorded !== null && recorded <= snap))) continue;
        if (r.sync?.resolution === 'refunded') continue;
        for (const l of r.sale.lines) m.set(l.product_id, D.add(m.get(l.product_id) || '0', l.quantity_base, D.QTY));
    }
    return m;
}

export async function verify(record) {
    return (await sha256Hex(JSON.stringify(record.sale))) === record.checksum;
}

/** Download every sale of this register as a JSON file (for a manager / reconciliation). */
export function exportFile(device, records) {
    const blob = new Blob([JSON.stringify({ exported_at: new Date().toISOString(), device: device.uuid, company: device.company, branch: device.branch, sales: records }, null, 2)], { type: 'application/json' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `shoppilot-offline-sales-${device.name.replace(/[^\w-]+/g, '_')}-${new Date().toISOString().slice(0, 10)}.json`;
    document.body.appendChild(a);
    a.click();
    setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
}

export async function otherDevicesWithPending(currentDevice) {
    const all = await transaction('outbox', 'readonly', (s) => request(s.outbox.index('status').getAll('pending')));
    return [...new Set(all.map((r) => r.device))].filter((d) => d !== currentDevice);
}
