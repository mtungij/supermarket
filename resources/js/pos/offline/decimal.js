/**
 * Exact decimal arithmetic for the offline till: a BigInt port of
 * App\Support\Decimal (bcmath). Never uses floats for money or quantities.
 *
 * Same semantics as the server:
 *   - intermediate scale 12, results TRUNCATED toward zero (bcmath)
 *   - round(v, s) = half up, away from zero (add/subtract 0.(s zeros)5, truncate)
 * Values are plain decimal strings ("2500.00", "0.5"), like on the server.
 */
const SCALE = 12;
const ONE = 10n ** BigInt(SCALE);
const RE = /^[+-]?(\d+(\.\d*)?|\.\d+)$/;

export const QTY = 4;
export const MONEY = 2;

export function isValid(v) {
    return (typeof v === 'string' || typeof v === 'number') && RE.test(String(v).trim());
}

/** string -> BigInt scaled by 10^12 (extra digits truncated, as bcmath does). */
function parse(v) {
    const s = String(v ?? '0').trim();
    if (!RE.test(s)) throw new Error(`Invalid decimal value [${s}].`);
    const neg = s.startsWith('-');
    const [int, frac = ''] = s.replace(/^[+-]/, '').split('.');
    const big = BigInt(int || '0') * ONE + BigInt((frac + '0'.repeat(SCALE)).slice(0, SCALE) || '0');
    return neg ? -big : big;
}

/** BigInt (scale 12) -> string with `scale` decimals, truncated toward zero. */
function show(big, scale) {
    const neg = big < 0n;
    let abs = neg ? -big : big;
    abs /= 10n ** BigInt(SCALE - scale);
    const str = abs.toString().padStart(scale + 1, '0');
    const out = scale === 0 ? str : `${str.slice(0, -scale)}.${str.slice(-scale)}`;
    return neg && abs !== 0n ? `-${out}` : out;
}

const trunc = (big, scale) => { const f = 10n ** BigInt(SCALE - scale); return (big / f) * f; };

export const add = (a, b, scale = SCALE) => show(trunc(parse(a) + parse(b), scale), scale);
export const sub = (a, b, scale = SCALE) => show(trunc(parse(a) - parse(b), scale), scale);
export const mul = (a, b, scale = SCALE) => show(trunc((parse(a) * parse(b)) / ONE, scale), scale);
export function div(a, b, scale = SCALE) {
    const d = parse(b);
    if (d === 0n) throw new Error('Division by zero.');
    return show(trunc((parse(a) * ONE) / d, scale), scale);
}

/** Round half up (away from zero); never "-0.00". */
export function round(v, scale) {
    const big = parse(v);
    const half = 5n * 10n ** BigInt(SCALE - scale - 1);
    const out = show(trunc(big < 0n ? big - half : big + half, scale), scale);
    return /^-0(\.0+)?$/.test(out) ? out.slice(1) : out;
}

export const cmp = (a, b) => { const x = parse(a); const y = parse(b); return x === y ? 0 : (x > y ? 1 : -1); };
export const isZero = (v) => parse(v) === 0n;
export const isPositive = (v) => parse(v) > 0n;
export const isNegative = (v) => parse(v) < 0n;
export const isWhole = (v) => parse(v) % ONE === 0n;
export const normalize = (v, scale = SCALE) => round(v, scale);

/** Significant fractional digits ("1.50" -> 1). */
export function scaleOf(v) {
    const s = show(parse(v), SCALE).replace(/0+$/, '').replace(/\.$/, '');
    const i = s.indexOf('.');
    return i < 0 ? 0 : s.length - i - 1;
}

/** Display without trailing zeros (quantities). */
export function trim(v) {
    const s = String(v ?? '0');
    if (!s.includes('.')) return s;
    const t = s.replace(/0+$/, '').replace(/\.$/, '');
    return t === '-0' ? '0' : t;
}

/** Money display with thousands separators (no float conversion). */
export function format(v, decimals = MONEY) {
    const r = round(String(v ?? '0'), decimals);
    const neg = r.startsWith('-');
    const [int, frac = ''] = r.replace('-', '').split('.');
    return `${neg ? '-' : ''}${int.replace(/\B(?=(\d{3})+(?!\d))/g, ',')}${decimals > 0 ? `.${frac}` : ''}`;
}
