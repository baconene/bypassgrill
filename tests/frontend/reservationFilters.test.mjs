import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import ts from 'typescript';

const source = fs.readFileSync(new URL('../../resources/js/components/reservations/reservations.ts', import.meta.url), 'utf8');
const js = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2022 } }).outputText;
const { matchesOrderType, normalizeOrderTypeFilter, deliveryAddress, orderTypeFilters, reservationNote } = await import('data:text/javascript;base64,' + Buffer.from(js).toString('base64'));

test('all order types and unassigned reservations filter independently', () => {
    const reservations = ['delivery', 'takeout', 'dine_in', null].map((order_type) => ({ order_type }));
    assert.equal(reservations.filter((r) => matchesOrderType(r, 'all')).length, 4);
    for (const type of ['delivery', 'takeout', 'dine_in']) {
        assert.deepEqual(reservations.filter((r) => matchesOrderType(r, type)), [{ order_type: type }]);
    }
    assert.deepEqual(reservations.filter((r) => matchesOrderType(r, 'unassigned')), [{ order_type: null }]);
    assert.deepEqual(orderTypeFilters.map(({ value }) => value), ['all', 'dine_in', 'takeout', 'delivery', 'unassigned']);
});

test('unknown saved filter falls back to the full list', () => {
    for (const filter of ['all', 'dine_in', 'takeout', 'delivery', 'unassigned']) {
        assert.equal(normalizeOrderTypeFilter(filter), filter);
    }
    assert.equal(normalizeOrderTypeFilter('obsolete'), 'all');
    assert.equal(normalizeOrderTypeFilter(null), 'all');
});

test('delivery addresses appear only for delivery and never in screenshot mode', () => {
    const customer_address = '  Sample road,\nSample town  ';
    assert.equal(deliveryAddress({ order_type: 'delivery', customer_address }, false), 'Sample road,\nSample town');
    for (const order_type of ['takeout', 'dine_in', null]) {
        assert.equal(deliveryAddress({ order_type, customer_address }, false), null);
    }
    assert.equal(deliveryAddress({ order_type: 'delivery', customer_address }, true), null);
    assert.equal(deliveryAddress({ order_type: 'delivery', customer_address: ' ' }, false), 'Address not recorded');
    assert.equal(deliveryAddress({ order_type: 'delivery', customer_address: null }, false), 'Address not recorded');
    assert.equal(deliveryAddress({ order_type: 'delivery' }, true), null);
});

test('reservation notes display across order types, preserving line breaks, and never in screenshot mode', () => {
    const notes = '  Extra sauce\nCall on arrival  ';
    for (const order_type of ['delivery', 'takeout', 'dine_in', null]) {
        assert.equal(reservationNote({ order_type, notes }, false), 'Extra sauce\nCall on arrival');
        assert.equal(reservationNote({ order_type, notes }, true), null);
    }
    for (const notes of [null, undefined, '', '  \n  ']) {
        assert.equal(reservationNote({ notes }, false), null);
    }
});
