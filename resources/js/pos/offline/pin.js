/**
 * Offline PIN: policy, lockout schedule and verifier (pure; no storage).
 *
 * verifier = HMAC-SHA256( pepperKey, PBKDF2-SHA256(secret, salt, 600 000 iterations, 256 bits) )
 *
 *  - secret: a PIN of 6–12 digits (no repeated or straight sequences) or a
 *    passphrase of 8+ characters. 4-digit PINs are refused.
 *  - salt: 16 random bytes per credential.
 *  - pepperKey: a random 256-bit server-issued value imported as a
 *    NON-EXTRACTABLE WebCrypto HMAC key (page scripts cannot read it), so the
 *    IndexedDB record alone (salt + verifier) cannot be brute-forced without
 *    also extracting the key from the browser's own storage.
 *  - 600 000 PBKDF2 iterations make every guess cost ~0.3–1 s on a till.
 *
 * Limits (stated plainly in docs §10): whoever controls the browser profile
 * or disk can eventually extract the key and guess offline; the lockouts
 * below stop guessing through the till's screen, and every offline sale is
 * re-checked by the server and attributed to the credential that unlocked it.
 */
export const ITERATIONS = 600_000;
export const KDF = `pbkdf2-sha256:${ITERATIONS}`;
export const MAX_FAILURES = 10;
export const FREE_TRIES = 3;

const COMMON = new Set(['123123', '112233', '121212', '123321', '696969', '159753', '147258', '159357', '000123', '102030']);

/** @returns {null|string} error key */
export function policy(secret) {
    const s = String(secret ?? '');
    if (/^\d+$/.test(s)) {
        if (s.length < 6) return 'pin_short';
        if (s.length > 12) return 'pin_long';
        const digits = [...s].map(Number);
        const step = digits[1] - digits[0];
        const straight = (step === 1 || step === -1 || step === 0) && digits.every((d, i) => i === 0 || d - digits[i - 1] === step);
        if (straight || COMMON.has(s) || /^(\d{2,3})\1+$/.test(s)) return 'pin_simple';
        return null;
    }
    if (s.length < 8) return 'pass_short';
    if (s.length > 64) return 'pass_long';
    return null;
}

/**
 * Wait after the n-th consecutive failure: none for the first 3, then
 * 30 s, 1 min, 5 min, 15 min, 30 min, 60 min; the 10th failure disables
 * the PIN until the cashier signs in online and sets a new one.
 * @returns {number|'disabled'} milliseconds to wait
 */
export function lockoutAfter(failures) {
    if (failures >= MAX_FAILURES) return 'disabled';
    const table = [0, 0, 0, 0, 30e3, 60e3, 300e3, 900e3, 1800e3, 3600e3];
    return table[failures] ?? 3600e3;
}

const hex = (buf) => [...new Uint8Array(buf)].map((b) => b.toString(16).padStart(2, '0')).join('');
export const fromHex = (h) => Uint8Array.from(h.match(/../g).map((x) => parseInt(x, 16)));

export function randomSalt() {
    return hex(crypto.getRandomValues(new Uint8Array(16)));
}

export async function importPepper(b64url) {
    const raw = Uint8Array.from(atob(b64url.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((b64url.length + 3) % 4)), (c) => c.charCodeAt(0));
    try {
        return await crypto.subtle.importKey('raw', raw, { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
    } finally {
        raw.fill(0);
    }
}

export async function verifier(secret, saltHex, pepperKey, iterations = ITERATIONS) {
    const material = await crypto.subtle.importKey('raw', new TextEncoder().encode(String(secret).normalize('NFKC')), 'PBKDF2', false, ['deriveBits']);
    const bits = await crypto.subtle.deriveBits({ name: 'PBKDF2', hash: 'SHA-256', salt: fromHex(saltHex), iterations }, material, 256);
    return hex(await crypto.subtle.sign('HMAC', pepperKey, bits));
}

/** Constant-time comparison of two hex strings. */
export function same(a, b) {
    if (typeof a !== 'string' || typeof b !== 'string' || a.length !== b.length) return false;
    let diff = 0;
    for (let i = 0; i < a.length; i++) diff |= a.charCodeAt(i) ^ b.charCodeAt(i);
    return diff === 0;
}
