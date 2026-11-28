// Offline PIN policy, lockouts and verifier (resources/js/pos/offline/pin.js). Run: npm run test:js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as pin from '../../resources/js/pos/offline/pin.js';

test('policy refuses short, simple and 4-digit PINs; accepts 6+ digit PINs and passphrases', () => {
    for (const bad of ['1234', '12345', '000000', '123456', '654321', '987654', '111111', '121212', '123123', '112233', '0123456789'])
        assert.notEqual(pin.policy(bad), null, bad);
    assert.equal(pin.policy('1234'), 'pin_short');
    assert.equal(pin.policy('1234567890123'), 'pin_long');
    assert.equal(pin.policy('short'), 'pass_short');
    for (const ok of ['482916', '73915840', 'mango juice 7', 'Duka-Bora!']) assert.equal(pin.policy(ok), null, ok);
});

test('lockout: 3 free tries, then growing waits, then disabled at 10', () => {
    assert.deepEqual([1, 2, 3].map(pin.lockoutAfter), [0, 0, 0]);
    assert.deepEqual([4, 5, 6, 7, 8, 9].map(pin.lockoutAfter), [30e3, 60e3, 300e3, 900e3, 1800e3, 3600e3]);
    assert.equal(pin.lockoutAfter(10), 'disabled');
    assert.equal(pin.lockoutAfter(25), 'disabled');
});

test('verifier: PBKDF2 600k + HMAC with a non-extractable pepper; salt and pepper both matter', async () => {
    const pepper = await pin.importPepper(Buffer.from(crypto.getRandomValues(new Uint8Array(32))).toString('base64url'));
    assert.equal(pepper.extractable, false);
    await assert.rejects(crypto.subtle.exportKey('raw', pepper));
    const salt = pin.randomSalt();
    assert.equal(salt.length, 32);
    const t = performance.now();
    const v = await pin.verifier('482916', salt, pepper);
    const ms = performance.now() - t;
    assert.equal(v.length, 64);
    assert.ok(ms > 20, `KDF should be slow, took ${ms.toFixed(0)} ms`);
    assert.ok(pin.same(v, await pin.verifier('482916', salt, pepper)));
    assert.ok(!pin.same(v, await pin.verifier('482917', salt, pepper)));
    assert.ok(!pin.same(v, await pin.verifier('482916', pin.randomSalt(), pepper)));
    const other = await pin.importPepper(Buffer.from(crypto.getRandomValues(new Uint8Array(32))).toString('base64url'));
    assert.ok(!pin.same(v, await pin.verifier('482916', salt, other)));
    assert.equal(pin.KDF, 'pbkdf2-sha256:600000');
});
