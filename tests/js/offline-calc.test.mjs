// Offline till arithmetic must equal the server's (vectors generated from PHP CartCalculator / toBase).
// Run: npm run test:js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import * as calc from '../../resources/js/pos/offline/calc.js';
import * as D from '../../resources/js/pos/offline/decimal.js';

const v = JSON.parse(readFileSync(new URL('../Fixtures/offline-cart-vectors.json', import.meta.url)));

test('line maths equals CartCalculator::line for every vector', () => {
    for (const { in: i, out } of v.lines) {
        assert.deepEqual(calc.line(i.q, i.p, i.d, i.r, i.inc), out, JSON.stringify(i));
    }
});

test('totals equal CartCalculator::totals', () => {
    const lines = v.lines.map(({ in: i }) => calc.line(i.q, i.p, i.d, i.r, i.inc));
    assert.deepEqual(calc.totals(lines), v.totals[0].out);
});

test('discount outside 0..gross is refused', () => {
    for (const { in: i } of v.errors) {
        assert.throws(() => calc.line(i.q, i.p, i.d, i.r, i.inc), (e) => e.key === 'discount_range');
    }
});

test('unit conversion follows UnitConversionService::toBase', () => {
    for (const row of v.to_base) {
        const product = { name: 'P', base_unit: 'Piece', whole: row.in.whole };
        const unit = { factor: row.in.factor };
        if (row.error) assert.throws(() => calc.toBase(product, unit, row.in.q), (e) => e.key === row.error, JSON.stringify(row.in));
        else assert.equal(calc.toBase(product, unit, row.in.q).quantityBase, row.out, JSON.stringify(row.in));
    }
});

test('cash: change from cash, short payment refused, applied = due', () => {
    assert.deepEqual(calc.cash('10,000', '7500.00'), { tendered: '10000.00', change: '2500.00', amount: '7500.00' });
    assert.deepEqual(calc.cash('7500', '7500.00'), { tendered: '7500.00', change: '0.00', amount: '7500.00' });
    assert.throws(() => calc.cash('7499.99', '7500.00'), (e) => e.key === 'cash_short' && e.params.amount === '0.01');
    for (const bad of ['', '0', '-5', 'abc', '1.001']) assert.throws(() => calc.cash(bad, '1.00'), (e) => e.key === 'cash_positive', bad);
});

test('decimal helpers match bcmath semantics', () => {
    assert.equal(D.round('2.345', 2), '2.35');
    assert.equal(D.round('-2.345', 2), '-2.35');
    assert.equal(D.round('-0.001', 2), '0.00');
    assert.equal(D.div('1', '3', 4), '0.3333');
    assert.equal(D.mul('1.5', '1.5', 2), '2.25');
    assert.equal(D.format('1234567.5'), '1,234,567.50');
    assert.equal(D.trim('2.5000'), '2.5');
    assert.equal(D.scaleOf('1.50'), 1);
});
