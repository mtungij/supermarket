/**
 * Offline cart, persisted in IndexedDB per register + cashier so a refresh,
 * crash or browser restart never loses it. The cart stores only ids and
 * what the cashier typed; prices, tax and stock are always worked out from
 * the register's local catalogue (and frozen only when the sale completes).
 *
 * The cart's client_uuid is created with the cart and kept until the sale is
 * saved: it is the idempotency key of the sale (double clicks, retries).
 */
import { get, put, del } from './db';
import * as calc from './calc';
import * as D from './decimal';

const key = (device, user) => `${device}|${user}`;

export async function load(device, userId) {
    return (await get('carts', key(device, userId))) || fresh(device, userId);
}

export function fresh(device, userId) {
    return { k: key(device, userId), device, user_id: userId, client_uuid: crypto.randomUUID(), lines: [], updated_at: new Date().toISOString() };
}

export const save = (cart) => put('carts', { ...cart, updated_at: new Date().toISOString() });
export const clear = (cart) => del('carts', cart.k);

/** Add one unit (scan/click); same product + unit adds to the existing line. */
export function addItem(cart, product, unit, barcode = null) {
    const existing = cart.lines.find((l) => l.product_id === product.id && l.product_unit_id === unit.id);
    if (existing) {
        existing.quantity = D.trim(D.add(existing.quantity, '1', D.QTY));
    } else {
        cart.lines.push({ key: crypto.randomUUID(), product_id: product.id, product_unit_id: unit.id, quantity: '1', discount: '0', barcode });
    }
    return cart;
}

/**
 * Price, validate and total the cart with the server's rules.
 * pendingBase: Map(product_id -> base quantity already sold offline, not yet synced).
 */
export function compute(cart, index, settings, session, pendingBase = new Map()) {
    const inclusive = !!settings.prices_include_tax;
    const canDiscount = (session?.permissions || []).includes('sales.discount');
    const usedBase = new Map();
    const lines = cart.lines.map((l, i) => {
        const product = index.byId.get(l.product_id);
        const unit = product?.units.find((u) => u.id === l.product_unit_id);
        const out = { ...l, product, unit, error: null, money: null };
        if (!product || !unit) { out.error = { key: 'not_in_catalogue' }; return out; }
        if (!D.isPositive(unit.price)) { out.error = { key: 'no_price', params: { product: product.name } }; return out; }
        try {
            const { quantity, quantityBase } = calc.toBase(product, unit, l.quantity, `lines.${i}.quantity`);
            const discount = calc.discountValue(l.discount, `lines.${i}.discount`);
            if (D.isPositive(discount) && !canDiscount) throw new calc.CalcError(`lines.${i}.discount`, 'discount_not_allowed');
            out.quantity = D.trim(quantity);
            out.quantity_n = quantity;
            out.quantity_base = quantityBase;
            out.money = calc.line(quantity, unit.price, discount, product.tax_rate, inclusive, `lines.${i}.discount`);
            usedBase.set(product.id, D.add(usedBase.get(product.id) || '0', quantityBase, D.QTY));
        } catch (e) {
            if (!(e instanceof calc.CalcError)) throw e;
            out.error = { key: e.key, params: e.params };
        }
        return out;
    });
    // stock estimate: last snapshot - unsynced offline sales - this cart (warning only; the server allocates at sync)
    for (const l of lines) {
        if (!l.product || !l.money) continue;
        const left = D.sub(D.sub(l.product.available || '0', pendingBase.get(l.product.id) || '0', D.QTY), usedBase.get(l.product.id) || '0', D.QTY);
        l.stock_left = left;
        l.stock_warning = D.isNegative(left);
    }
    const valid = lines.length > 0 && lines.every((l) => l.money);
    return { lines, valid, canDiscount, totals: calc.totals(lines.filter((l) => l.money).map((l) => l.money)) };
}
