/*
 * Statistics chart series (FEAT-0004 R16):
 * src/Resources/app/administration/src/statistics-chart/statistics-chart.js
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { FIGURES, MAX_GROUPS, chartSeries, dayTimestamp, groupName } from '../../src/Resources/app/administration/src/statistics-chart/statistics-chart.js';

const DAYS = ['2026-11-22', '2026-11-23', '2026-11-24'];

function values(base) {
    return {
        impressions: [base, base + 1, base + 2],
        clicks: [base * 10, base * 10 + 1, base * 10 + 2],
        addToCart: [base * 100, 0, 0],
        orders: [0, base * 1000, 0],
        revenue: [0, 0, base + 0.5],
    };
}

const NAMES = {
    total: 'Total',
    others: 'Others',
    group: (group) => groupName(group, { s1: 'Setup one', 'cart': 'Cart' }, (name) => `${name} (deleted)`),
};

const ys = (line) => line.data.map((point) => point.y);

test('total only: one line per figure, x = UTC day timestamps', () => {
    const series = { days: DAYS, total: values(1), groups: [], others: null };

    for (const figure of FIGURES) {
        const lines = chartSeries(series, figure, 'none', NAMES);
        assert.equal(lines.length, 1, figure);
        assert.equal(lines[0].name, 'Total');
        assert.deepEqual(ys(lines[0]), values(1)[figure], figure);
        assert.deepEqual(lines[0].data.map((point) => point.x), DAYS.map(dayTimestamp));
    }
    assert.equal(dayTimestamp('2026-11-24'), Date.UTC(2026, 10, 24));
});

test('split by setup and by placement: total, one line per group (labels from the tables), others', () => {
    const bySetup = chartSeries({
        days: DAYS,
        total: values(9),
        groups: [
            { key: 's1', setupId: 's1', name: 'Old name', deleted: false, placement: null, pageType: null, values: values(2) },
            { key: 's2', setupId: 's2', name: 'Gone', deleted: true, placement: null, pageType: null, values: values(3) },
        ],
        others: values(4),
    }, 'clicks', 'setup', NAMES);

    assert.deepEqual(bySetup.map((line) => line.name), ['Total', 'Setup one', 'Gone (deleted)', 'Others']);
    assert.deepEqual(bySetup.map(ys), [values(9).clicks, values(2).clicks, values(3).clicks, values(4).clicks]);

    const byPlacement = chartSeries({
        days: DAYS,
        total: values(9),
        groups: [{ key: 'cart', setupId: null, name: null, deleted: false, placement: 'cart', pageType: '', values: values(5) }],
        others: null,
    }, 'revenue', 'placement', NAMES);

    assert.deepEqual(byPlacement.map((line) => line.name), ['Total', 'Cart']);
    assert.deepEqual(ys(byPlacement[1]), values(5).revenue);
});

test('top 10 plus others: groups beyond 10 are added to others', () => {
    const groups = Array.from({ length: 12 }, (_, index) => ({ key: `g${index}`, setupId: `g${index}`, name: `G${index}`, deleted: false, values: values(index + 1) }));
    const lines = chartSeries({ days: DAYS, total: values(0), groups, others: values(100) }, 'impressions', 'setup', NAMES);

    assert.equal(lines.length, 1 + MAX_GROUPS + 1);
    assert.equal(lines.at(-1).name, 'Others');
    // others = the server's others + groups 11 and 12
    assert.deepEqual(ys(lines.at(-1)), [100 + 11 + 12, 101 + 12 + 13, 102 + 13 + 14]);

    // exactly 10 groups and no others: no "others" line
    const ten = chartSeries({ days: DAYS, total: values(0), groups: groups.slice(0, 10), others: null }, 'impressions', 'setup', NAMES);
    assert.equal(ten.at(-1).name, 'G9');
});

test('days without data are 0, also with missing or short value lists', () => {
    const lines = chartSeries({
        days: DAYS,
        total: { impressions: [5], clicks: [] },
        groups: [{ key: 's1', setupId: 's1', name: 'S', deleted: false, values: {} }],
        others: null,
    }, 'impressions', 'setup', NAMES);

    assert.deepEqual(ys(lines[0]), [5, 0, 0]);
    assert.deepEqual(ys(lines[1]), [0, 0, 0]);
    assert.deepEqual(chartSeries(null, 'impressions', 'none', NAMES), []);
});
