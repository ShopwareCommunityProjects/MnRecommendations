/*
 * Statistics tab helpers (FEAT-0004 R14, R15, R17, R19):
 * src/Resources/app/administration/src/module/mn-recommendations/service/statistics.js
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
    COLUMNS,
    NO_VALUE,
    formatCell,
    originText,
    placementRows,
    requestBody,
    setupRows,
    sortRows,
    toCsv,
} from '../../src/Resources/app/administration/src/module/mn-recommendations/service/statistics.js';

const SNIPPETS = {
    'mn-recommendations.statistics.element': 'Element',
    'mn-recommendations.statistics.pageTypes.product': 'Product page',
    'mn-recommendations.statistics.pageTypes.category': 'Category page',
    'mn-recommendations.statistics.unknownSetup': 'Unknown setup',
    'mn-recommendations.statistics.deletedName': '{name} (deleted)',
    'mn-recommendations.placements.cart.label': 'Cart',
};
const t = (key, params = {}) => (SNIPPETS[key] ?? key).replace(/\{(\w+)\}/g, (_, name) => params[name]);
const te = (key) => Object.hasOwn(SNIPPETS, key);

const FORMAT = {
    number: (value) => String(value),
    percent: (value) => `${(value * 100).toFixed(1)} %`,
    currency: (value) => `EUR ${value.toFixed(2)}`,
    deleted: (label) => `${label} (deleted)`,
};

// API rows (StatisticsController docblock); every column has a different order.
const SETUPS = [
    { setupId: 'a', name: 'Alpha', deleted: false, impressions: 100, clicks: 10, addToCart: 1, orders: 4, revenue: 30.5 },
    { setupId: 'b', name: 'Bravo', deleted: true, impressions: 50, clicks: 20, addToCart: 3, orders: 2, revenue: 99.0 },
    { setupId: 'c', name: 'Charlie', deleted: false, impressions: 0, clicks: 0, addToCart: 2, orders: 0, revenue: 0.0 },
];

test('rates: click-through and conversion from the sums, "–" for 0 impressions and for 0 clicks', () => {
    const rows = setupRows([
        ...SETUPS,
        { setupId: 'd', name: 'Delta', deleted: false, impressions: 40, clicks: 0, addToCart: 0, orders: 0, revenue: 0 },
    ], t);
    const byId = Object.fromEntries(rows.map((row) => [row.setupId, row]));

    assert.equal(byId.a.ctr, 0.1);
    assert.equal(byId.a.conversion, 0.4);
    assert.equal(formatCell(byId.a, 'ctr', FORMAT), '10.0 %');
    // 0 impressions: both rates have no divisor
    assert.equal(formatCell(byId.c, 'ctr', FORMAT), NO_VALUE);
    assert.equal(formatCell(byId.c, 'conversion', FORMAT), NO_VALUE);
    // impressions but 0 clicks: click-through 0 %, conversion "–"
    assert.equal(formatCell(byId.d, 'ctr', FORMAT), '0.0 %');
    assert.equal(formatCell(byId.d, 'conversion', FORMAT), NO_VALUE);
});

test('sorting: every column in both directions; "–" counts as the lowest rate', () => {
    const rows = setupRows(SETUPS, t);
    const expected = {
        label: ['a', 'b', 'c'],
        impressions: ['c', 'b', 'a'],
        clicks: ['c', 'a', 'b'],
        ctr: ['c', 'a', 'b'],
        addToCart: ['a', 'c', 'b'],
        orders: ['c', 'b', 'a'],
        revenue: ['c', 'a', 'b'],
        conversion: ['c', 'b', 'a'],
    };

    assert.deepEqual(Object.keys(expected), COLUMNS);
    for (const column of COLUMNS) {
        const ids = (direction) => sortRows(rows, column, direction).map((row) => row.setupId);
        assert.deepEqual(ids('ASC'), expected[column], `${column} ASC`);
        assert.deepEqual(ids('DESC'), [...expected[column]].reverse(), `${column} DESC`);
    }
    assert.deepEqual(rows.map((row) => row.setupId), ['a', 'b', 'c'], 'sortRows returns a copy');
});

test('deleted setups are marked; a deleted setup without a name gets a fallback label', () => {
    const rows = setupRows([...SETUPS, { setupId: 'x', name: null, deleted: true, impressions: 1, clicks: 0, addToCart: 0, orders: 0, revenue: 0 }], t);

    assert.deepEqual(rows.map((row) => row.deleted), [false, true, false, true]);
    assert.equal(formatCell(rows[1], 'label', FORMAT), 'Bravo (deleted)');
    assert.equal(formatCell(rows[3], 'label', FORMAT), 'Unknown setup (deleted)');
    assert.equal(formatCell(rows[0], 'label', FORMAT), 'Alpha');
});

test('placement labels: element rows with their page type, registry labels, unknown placements by name', () => {
    const rows = placementRows([
        { key: 'mn-recommendations|product', placement: 'mn-recommendations', pageType: 'product', impressions: 1, clicks: 0, addToCart: 0, orders: 0, revenue: 0 },
        { key: 'mn-recommendations|category', placement: 'mn-recommendations', pageType: 'category', impressions: 1, clicks: 0, addToCart: 0, orders: 0, revenue: 0 },
        { key: 'cart', placement: 'cart', pageType: '', impressions: 1, clicks: 0, addToCart: 0, orders: 0, revenue: 0 },
        { key: 'exampleCheckoutFinish', placement: 'exampleCheckoutFinish', pageType: '', impressions: 1, clicks: 0, addToCart: 0, orders: 0, revenue: 0 },
        { key: 'removedExtension', placement: 'removedExtension', pageType: '', impressions: 1, clicks: 0, addToCart: 0, orders: 0, revenue: 0 },
    ], t, (key) => te(key) || key === 'example.label', { exampleCheckoutFinish: 'example.label' });

    assert.deepEqual(rows.map((row) => row.label), [
        'Element · Product page',
        'Element · Category page',
        'Cart',
        'example.label',
        'removedExtension',
    ]);
});

test('CSV (R17): the active filters, then the shown rows with the table columns and cells', () => {
    const rows = sortRows(setupRows(SETUPS, t), 'revenue', 'DESC');
    const headers = Object.fromEntries(COLUMNS.map((column) => [column, column === 'label' ? 'Setup' : `H:${column}`]));
    const csv = toCsv(rows, {
        headers,
        filters: [['Sales channel', 'Storefront; DE'], ['Setup', 'All'], ['Period', '2026-10-26 – 2026-11-24 (UTC)']],
        format: FORMAT,
    });

    assert.ok(csv.startsWith('﻿'), 'UTF-8 BOM');
    assert.deepEqual(csv.slice(1).split('\r\n'), [
        'Sales channel;"Storefront; DE"',
        'Setup;All',
        'Period;2026-10-26 – 2026-11-24 (UTC)',
        '',
        'Setup;H:impressions;H:clicks;H:ctr;H:addToCart;H:orders;H:revenue;H:conversion',
        'Bravo (deleted);50;20;40.0 %;3;2;EUR 99.00;10.0 %',
        'Alpha;100;10;10.0 %;1;4;EUR 30.50;40.0 %',
        `Charlie;0;0;${NO_VALUE};2;0;EUR 0.00;${NO_VALUE}`,
        '',
    ]);
    // the cells are the table's cells
    assert.equal(csv.split('\r\n')[5].split(';')[3], formatCell(rows[0], 'ctr', FORMAT));
});

test('request body: presets end today (UTC), a custom range needs both days in order', () => {
    assert.deepEqual(requestBody({ preset: 'last7' }, '2026-11-24'), {
        salesChannelId: null, setupId: null, from: '2026-11-18', to: '2026-11-24', figure: 'impressions', split: 'none',
    });
    assert.equal(requestBody({ preset: 'last90' }, '2026-11-24').from, '2026-08-27');
    assert.deepEqual(
        requestBody({ preset: 'custom', from: '2026-01-01', to: '2026-01-31', salesChannelId: 'sc', setupId: 's', figure: 'revenue', split: 'setup' }, '2026-11-24'),
        { salesChannelId: 'sc', setupId: 's', from: '2026-01-01', to: '2026-01-31', figure: 'revenue', split: 'setup' },
    );
    assert.equal(requestBody({ preset: 'custom', from: '2026-01-31', to: '2026-01-01' }, '2026-11-24'), null);
    assert.equal(requestBody({ preset: 'custom', from: '2026-01-31', to: null }, '2026-11-24'), null);
});

test('order line origin text (R19): setup and placement, deleted setups marked', () => {
    assert.equal(
        originText(t, te, { setupId: 'a', setupName: 'Alpha', deleted: false, placement: 'mn-recommendations', pageType: 'product' }),
        'Alpha · Element · Product page',
    );
    assert.equal(
        originText(t, te, { setupId: 'b', setupName: 'Bravo', deleted: true, placement: 'cart', pageType: '' }),
        'Bravo (deleted) · Cart',
    );
});
