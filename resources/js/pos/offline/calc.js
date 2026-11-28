/**
 * Offline sale arithmetic: a line-by-line port of
 * App\Services\Pos\CartCalculator, UnitConversionService::toBase and the
 * cash rules of CheckoutService::payments(). Shared test vectors
 * (tests/Fixtures/offline-cart-vectors.json) are checked against BOTH the
 * PHP and this implementation, so the till and the server agree to the cent.
 *
 * Errors are CalcError(field, message key, params) so the UI can translate.
 */
import * as D from './decimal.js';

export class CalcError extends Error {
    constructor(field, key, params = {}) {
        super(key);
        this.field = field;
        this.key = key;
        this.params = params;
    }
}

/**
 *   gross   = round2(quantity x unit_price)
 *   taxable = gross - discount        (0 <= discount <= gross)
 *   inclusive: tax = round2(taxable x rate / (100 + rate)); net = taxable - tax; total = taxable
 *   exclusive: tax = round2(taxable x rate / 100);          net = taxable;       total = taxable + tax
 */
export function line(quantity, unitPrice, discount, taxRate, pricesIncludeTax, field = 'discount') {
    const gross = D.round(D.mul(quantity, unitPrice), D.MONEY);
    const disc = D.round(discount === '' || discount == null ? '0' : discount, D.MONEY);
    if (D.isNegative(disc) || D.cmp(disc, gross) > 0) throw new CalcError(field, 'discount_range');
    const taxable = D.sub(gross, disc, D.MONEY);
    let tax; let net; let total;
    if (pricesIncludeTax) {
        tax = D.round(D.div(D.mul(taxable, taxRate), D.add('100', taxRate)), D.MONEY);
        net = D.sub(taxable, tax, D.MONEY);
        total = taxable;
    } else {
        tax = D.round(D.div(D.mul(taxable, taxRate), '100'), D.MONEY);
        net = taxable;
        total = D.add(taxable, tax, D.MONEY);
    }
    return { gross, discount: disc, tax, net, total };
}

export function totals(lines) {
    const sum = (k) => lines.reduce((c, l) => D.add(c, l[k], D.MONEY), '0.00');
    return { subtotal: sum('gross'), discount: sum('discount'), tax: sum('tax'), net: sum('net'), total: sum('total') };
}

/** Quantity in base units, with the server's validation rules. */
export function toBase(product, unit, quantity, field = 'quantity') {
    const q = String(quantity ?? '').replace(/,/g, '').trim();
    if (!D.isValid(q) || D.scaleOf(q) > D.QTY) throw new CalcError(field, 'qty_decimals');
    const n = D.normalize(q, D.QTY);
    if (!D.isPositive(n)) throw new CalcError(field, 'qty_positive');
    const base = D.mul(n, unit.factor);
    if (D.scaleOf(base) > D.QTY) throw new CalcError(field, 'qty_inexact', { base: product.base_unit });
    if (product.whole && !D.isWhole(base)) throw new CalcError(field, 'qty_whole', { product: product.name, base: product.base_unit });
    return { quantity: n, quantityBase: D.normalize(base, D.QTY) };
}

/** Discount input -> 2 dp string (or error), like CheckoutService. */
export function discountValue(input, field = 'discount') {
    const d = String(input ?? '').replace(/,/g, '').trim() || '0';
    if (!D.isValid(d) || D.scaleOf(d) > D.MONEY) throw new CalcError(field, 'discount_invalid');
    return D.round(d, D.MONEY);
}

/**
 * Cash only: tendered >= due; change = tendered - due; applied = due.
 * Same rule as CheckoutService::payments() for a single cash line.
 */
export function cash(tenderedInput, due) {
    const t = String(tenderedInput ?? '').replace(/,/g, '').trim();
    if (!D.isValid(t) || !D.isPositive(t) || D.scaleOf(t) > D.MONEY) throw new CalcError('tendered', 'cash_positive');
    const tendered = D.normalize(t, D.MONEY);
    if (D.cmp(tendered, due) < 0) throw new CalcError('tendered', 'cash_short', { amount: D.format(D.sub(due, tendered)) });
    const change = D.round(D.sub(tendered, due), D.MONEY);
    return { tendered, change, amount: D.sub(tendered, change, D.MONEY) };
}
