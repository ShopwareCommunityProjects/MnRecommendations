import test from 'node:test';
import assert from 'node:assert/strict';
import { normalizeTypes, normalizePlacements, label, isTypeAllowed } from '../../src/Resources/app/administration/src/module/mn-recommendations/service/registry.js';
import { toState, fromState, isSupported, createDefaultConfig } from '../../src/Resources/app/administration/src/module/mn-recommendations/service/rule-based-config.js';
import { buildMatrix, collectChanges, validateMatrix, setupsForPlacement, isCellChanged, boxSettingsErrorsByCell } from '../../src/Resources/app/administration/src/module/mn-recommendations/service/placement-matrix.js';
import { configErrorMessages } from '../../src/Resources/app/administration/src/module/mn-recommendations/service/config-errors.js';

const PLACEMENTS = normalizePlacements([
    { name: 'cart', labelSnippet: 'mn-recommendations.placements.cart.label', supportsSalesChannelSwitch: true, allowedTypes: null },
    { name: 'autoRecentlyViewed', labelSnippet: 'mn-recommendations.placements.autoRecentlyViewed.label', supportsSalesChannelSwitch: true, allowedTypes: ['recentlyViewed'] },
    { name: 'thirdParty', labelSnippet: 'x', supportsSalesChannelSwitch: false, allowedTypes: null },
]);

test('types: contract fields and convention fallback, third-party type kept', () => {
    const types = normalizeTypes([
        { name: 'ruleBased', labelSnippet: 'mn-recommendations.types.ruleBased.label', configComponent: 'mn-recommendations-type-config-ruleBased', isShopperSpecific: false, requiresSourceProduct: true },
        { name: 'newArrivals' },
        { foo: 1 },
    ]);
    assert.equal(types.length, 2);
    assert.equal(types[1].labelSnippet, 'mn-recommendations.types.newArrivals.label');
    assert.equal(types[1].configComponent, 'mn-recommendations-type-config-newArrivals');
    const t = (k) => `T(${k})`;
    assert.equal(label(t, () => false, types[1].labelSnippet, 'newArrivals'), 'newArrivals');
    assert.equal(label(t, () => true, types[0].labelSnippet, 'ruleBased'), 'T(mn-recommendations.types.ruleBased.label)');
});

test('placements: allowedTypes filter', () => {
    assert.equal(isTypeAllowed(PLACEMENTS[0], 'alsoBought'), true);
    assert.equal(isTypeAllowed(PLACEMENTS[1], 'alsoBought'), false);
    const setups = [{ id: 'a', type: 'recentlyViewed' }, { id: 'b', type: 'ruleBased' }];
    assert.deepEqual(setupsForPlacement(PLACEMENTS[1], setups).map((s) => s.id), ['a']);
    assert.equal(setupsForPlacement(PLACEMENTS[0], setups).length, 2);
});

test('matrix: missing rows are inactive (autoRecentlyViewed off after install)', () => {
    const m = buildMatrix(PLACEMENTS, ['sc1', 'sc2'], []);
    for (const p of PLACEMENTS) for (const sc of ['sc1', 'sc2']) {
        assert.deepEqual([m[p.name][sc].active, m[p.name][sc].setupId, m[p.name][sc].id, m[p.name][sc].boxSettings], [false, null, null, null]);
    }
    assert.deepEqual(collectChanges(m, PLACEMENTS), []);
});

test('matrix: changes produce one row per placement and channel, updating existing rows', () => {
    const m = buildMatrix(PLACEMENTS, ['sc1', 'sc2'], [{ id: 'row1', placement: 'cart', salesChannelId: 'sc1', setupId: 'b', active: true }]);
    m.cart.sc1.active = false;
    m.cart.sc2.setupId = 'b'; m.cart.sc2.active = true;
    m.thirdParty.sc1.setupId = 'b';
    const changes = collectChanges(m, PLACEMENTS);
    assert.deepEqual(changes, [
        { id: 'row1', placement: 'cart', salesChannelId: 'sc1', setupId: 'b', active: false, boxSettings: null },
        { id: null, placement: 'cart', salesChannelId: 'sc2', setupId: 'b', active: true, boxSettings: null },
        { id: null, placement: 'thirdParty', salesChannelId: 'sc1', setupId: 'b', active: true, boxSettings: null },
    ]);
});

const COMPACT = { v: 1, size: 'compact', parts: ['image', 'name', 'price'] };

test('matrix: a cell changed only in box settings is collected with boxSettings (S1 only)', () => {
    const m = buildMatrix(PLACEMENTS, ['sc1', 'sc2'], [
        { id: 'row1', placement: 'autoRecentlyViewed', salesChannelId: 'sc1', setupId: 'a', active: true, boxSettings: null },
        { id: 'row2', placement: 'autoRecentlyViewed', salesChannelId: 'sc2', setupId: 'a', active: true, boxSettings: null },
    ]);
    assert.equal(m.autoRecentlyViewed.sc1.boxSettings, null);
    m.autoRecentlyViewed.sc1.boxSettings = { ...COMPACT, parts: [...COMPACT.parts] };
    assert.equal(isCellChanged(m.autoRecentlyViewed.sc1), true);
    assert.equal(isCellChanged(m.autoRecentlyViewed.sc2), false);
    assert.deepEqual(collectChanges(m, PLACEMENTS), [
        { id: 'row1', placement: 'autoRecentlyViewed', salesChannelId: 'sc1', setupId: 'a', active: true, boxSettings: COMPACT },
    ]);
    // A cell without a row gets one with box settings, inactive, without a setup.
    m.cart.sc2.boxSettings = COMPACT;
    assert.deepEqual(collectChanges(m, PLACEMENTS)[0], { id: null, placement: 'cart', salesChannelId: 'sc2', setupId: null, active: false, boxSettings: COMPACT });
    assert.deepEqual(validateMatrix(m, PLACEMENTS, {}), []);
});

test('matrix: box settings switched back to the stored value or reordered keys are not a change', () => {
    const stored = { v: 1, size: 'compact', parts: ['image', 'name'] };
    const m = buildMatrix(PLACEMENTS, ['sc1'], [{ id: 'row1', placement: 'cart', salesChannelId: 'sc1', setupId: 'b', active: true, boxSettings: stored }]);
    // buildMatrix copies the stored value: editing the cell never mutates the original.
    m.cart.sc1.boxSettings.parts.push('price');
    assert.deepEqual(stored.parts, ['image', 'name']);
    assert.equal(isCellChanged(m.cart.sc1), true);
    m.cart.sc1.boxSettings = { parts: ['image', 'name'], size: 'compact', v: 1 };
    assert.equal(isCellChanged(m.cart.sc1), false);
    assert.deepEqual(collectChanges(m, PLACEMENTS), []);
    // Reset to default (null) is a change written as null.
    m.cart.sc1.boxSettings = null;
    assert.deepEqual(collectChanges(m, PLACEMENTS), [{ id: 'row1', placement: 'cart', salesChannelId: 'sc1', setupId: 'b', active: true, boxSettings: null }]);
});

test('matrix: unchanged cells with box settings, even unreadable ones, are not rewritten and never block', () => {
    const m = buildMatrix(PLACEMENTS, ['sc1', 'sc2'], [
        { id: 'row1', placement: 'cart', salesChannelId: 'sc1', setupId: 'b', active: true, boxSettings: COMPACT },
        { id: 'row2', placement: 'cart', salesChannelId: 'sc2', setupId: 'b', active: true, boxSettings: { v: 2, layout: 'grid' } },
        { id: 'row3', placement: 'thirdParty', salesChannelId: 'sc1', setupId: 'b', active: true, boxSettings: 'broken' },
    ]);
    assert.deepEqual(collectChanges(m, PLACEMENTS), []);
    assert.deepEqual(validateMatrix(m, PLACEMENTS, { b: 'ruleBased' }), []);
});

test('matrix: invalid box settings block saving', () => {
    const m = buildMatrix(PLACEMENTS, ['sc1'], []);
    m.cart.sc1.boxSettings = { v: 1, size: 'normal', parts: ['price'] };
    m.thirdParty.sc1.boxSettings = { v: 1, size: 'huge', parts: ['name'] };
    m.autoRecentlyViewed.sc1.boxSettings = COMPACT;
    assert.deepEqual(validateMatrix(m, PLACEMENTS, {}), [
        { placement: 'cart', salesChannelId: 'sc1', reason: 'boxSettingsInvalid' },
        { placement: 'thirdParty', salesChannelId: 'sc1', reason: 'boxSettingsInvalid' },
    ]);
});

test('matrix: a placement without a sales channel switch keeps its active semantics with box settings', () => {
    const m = buildMatrix(PLACEMENTS, ['sc1', 'sc2'], [{ id: 'row9', placement: 'thirdParty', salesChannelId: 'sc1', setupId: 'b', active: true }]);
    // Only box settings changed: still active, because a setup is chosen.
    m.thirdParty.sc1.boxSettings = COMPACT;
    // Box settings without a setup: stored inactive.
    m.thirdParty.sc2.boxSettings = COMPACT;
    assert.deepEqual(collectChanges(m, PLACEMENTS), [
        { id: 'row9', placement: 'thirdParty', salesChannelId: 'sc1', setupId: 'b', active: true, boxSettings: COMPACT },
        { id: null, placement: 'thirdParty', salesChannelId: 'sc2', setupId: null, active: false, boxSettings: COMPACT },
    ]);
    assert.deepEqual(validateMatrix(m, PLACEMENTS, { b: 'ruleBased' }), []);
});

test('matrix: a box-settings-only change of a placement without switch keeps the stored active state', () => {
    // Stored inactive although a setup is set (written by another tool or an older version).
    const m = buildMatrix(PLACEMENTS, ['sc1', 'sc2'], [
        { id: 'row1', placement: 'thirdParty', salesChannelId: 'sc1', setupId: 'b', active: false },
        { id: 'row2', placement: 'thirdParty', salesChannelId: 'sc2', setupId: 'b', active: false },
    ]);
    m.thirdParty.sc1.boxSettings = COMPACT;
    // A setup change still recalculates active.
    m.thirdParty.sc2.boxSettings = COMPACT;
    m.thirdParty.sc2.setupId = 'c';
    assert.deepEqual(collectChanges(m, PLACEMENTS), [
        { id: 'row1', placement: 'thirdParty', salesChannelId: 'sc1', setupId: 'b', active: false, boxSettings: COMPACT },
        { id: 'row2', placement: 'thirdParty', salesChannelId: 'sc2', setupId: 'c', active: true, boxSettings: COMPACT },
    ]);
});

test('matrix: server violations on /boxSettings/<n> map to their cell', () => {
    const changes = [
        { placement: 'cart', salesChannelId: 'sc1' },
        { placement: 'thirdParty', salesChannelId: 'sc2' },
    ];
    const errors = [
        // raw sync response pointer
        { code: 'mn-recommendations.boxSettings.errors.nameOrImageRequired', detail: 'd', source: { pointer: '/x/0/boxSettings/0' } },
        // pointer after the administration repository stripped the operation key
        { code: 'mn-recommendations.boxSettings.errors.invalid', detail: 'd', source: { pointer: '1/boxSettings/0' } },
        { code: 'mn-recommendations.boxSettings.errors.invalid', detail: 'd', source: { pointer: '1/boxSettings/1' } },
        { code: 'other', source: { pointer: '/x/0/setupId' } },
        { code: 'other', source: { pointer: '/x/7/boxSettings/0' } },
        { code: 'other' },
    ];
    assert.deepEqual(boxSettingsErrorsByCell(errors, changes), {
        'cart|sc1': [{ code: 'mn-recommendations.boxSettings.errors.nameOrImageRequired', detail: 'd' }],
        'thirdParty|sc2': [{ code: 'mn-recommendations.boxSettings.errors.invalid', detail: 'd' }],
    });
    assert.deepEqual(boxSettingsErrorsByCell(undefined, changes), {});
});

test('matrix: untouched cells of a placement without switch are never rewritten', () => {
    const m = buildMatrix(PLACEMENTS, ['sc1'], [{ id: 'row9', placement: 'thirdParty', salesChannelId: 'sc1', setupId: 'b', active: false }]);
    assert.deepEqual(collectChanges(m, PLACEMENTS), []);
});

test('matrix: validation', () => {
    const m = buildMatrix(PLACEMENTS, ['sc1'], []);
    m.cart.sc1.active = true;
    m.autoRecentlyViewed.sc1.setupId = 'b';
    assert.deepEqual(validateMatrix(m, PLACEMENTS, { b: 'ruleBased' }), [
        { placement: 'cart', salesChannelId: 'sc1', reason: 'missingSetup' },
        { placement: 'autoRecentlyViewed', salesChannelId: 'sc1', reason: 'typeNotAllowed' },
    ]);
});

test('matrix: an unchanged active cell without a setup never blocks a change in another channel (R4)', () => {
    // channel A keeps the row a deleted setup left behind; the merchandiser changes channel B
    const m = buildMatrix(PLACEMENTS, ['scA', 'scB'], [{ id: 'broken', placement: 'autoRecentlyViewed', salesChannelId: 'scA', setupId: null, active: true }]);
    m.cart.scB.setupId = 'b'; m.cart.scB.active = true;
    assert.deepEqual(validateMatrix(m, PLACEMENTS, { b: 'ruleBased' }), []);
    assert.deepEqual(collectChanges(m, PLACEMENTS).map((c) => `${c.placement}|${c.salesChannelId}`), ['cart|scB']);

    // positive control: the same cell, once changed (box settings) and still active without a setup, blocks
    m.autoRecentlyViewed.scA.boxSettings = COMPACT;
    assert.deepEqual(validateMatrix(m, PLACEMENTS, { b: 'ruleBased' }), [
        { placement: 'autoRecentlyViewed', salesChannelId: 'scA', reason: 'missingSetup' },
    ]);
});

test('ruleBased config v1 round trip: "Similar shirts"', () => {
    const state = toState(null);
    state.sameManufacturer = true; state.priceRange = true; state.priceMode = 'range'; state.percentBelow = 20; state.percentAbove = 20;
    assert.deepEqual(fromState(state), { v: 1, rules: [{ type: 'sameManufacturer' }, { type: 'priceRange', mode: 'range', percentBelow: 20, percentAbove: 20 }] });
    const s2 = toState({ v: 1, rules: [{ type: 'priceRange', mode: 'cheaperOnly' }, { type: 'sharedProperty', propertyGroupId: 'G' }, { type: 'sharedProperty', propertyGroupId: 'h' }, { type: 'future', x: 1 }] });
    assert.equal(s2.priceMode, 'cheaperOnly');
    assert.equal(s2.propertyGroupId, 'G');
    assert.deepEqual(fromState(s2).rules, [{ type: 'sharedProperty', propertyGroupId: 'g' }, { type: 'priceRange', mode: 'cheaperOnly' }, { type: 'sharedProperty', propertyGroupId: 'h' }, { type: 'future', x: 1 }]);
    assert.equal(isSupported({ v: 2 }), false);
    assert.equal(isSupported(null), true);
    assert.deepEqual(createDefaultConfig(), { v: 1, rules: [] });
});

test('config errors: /config pointers, global.error-codes resolution, fallback to detail', () => {
    const known = new Set(['global.error-codes.mn-recommendations.setup.errors.invalidConfig']);
    const resp = { response: { data: { errors: [
        { code: 'mn-recommendations.setup.errors.invalidConfig', detail: 'x', source: { pointer: '/config' } },
        { code: 'SOMETHING', detail: 'Raw detail', source: { pointer: '/0/config' } },
        { code: 'c1', detail: 'name missing', source: { pointer: '/name' } },
    ] } } };
    assert.deepEqual(configErrorMessages(resp, (k) => `T(${k})`, (k) => known.has(k)), [
        'T(global.error-codes.mn-recommendations.setup.errors.invalidConfig)',
        'Raw detail',
    ]);
    assert.deepEqual(configErrorMessages(new Error('x'), (k) => k, () => true), []);
});

test('acl: the module viewer may read the registry endpoints, core roles get read access to setups', async () => {
    // tests/Integration/CrossCutting/AdminAclTest.php checks these privileges against the Admin API
    const entries = [];
    const coreMappings = ['cms', 'product', 'category'].map((key) => ({ category: 'permissions', key }));
    globalThis.Shopware = {
        Service: (name) => {
            assert.equal(name, 'privileges');
            return {
                addPrivilegeMappingEntry: (entry) => entries.push(entry),
                getPrivilegesMappings: () => coreMappings,
            };
        },
    };
    try {
        await import('../../src/Resources/app/administration/src/module/mn-recommendations/acl/index.js');
    } finally {
        delete globalThis.Shopware;
    }

    const byKey = Object.fromEntries(entries.map((entry) => [entry.key, entry]));
    const setupRead = ['mn_recommendation_setup:read', 'mn_recommendation_setup_translation:read'];

    // GET /api/_action/mn-recommendations/types and /placements
    const viewer = byKey.mn_recommendation_setup.roles.viewer.privileges;
    assert.ok(viewer.includes('mn_recommendation_setup:read'));
    assert.ok(viewer.includes('mn_recommendation_placement_setting:read'));
    // FEAT-0004 R20: the viewer role sees the statistics; the core roles don't
    assert.ok(viewer.includes('mn_recommendation_statistics:read'));
    for (const key of ['cms', 'product', 'category']) {
        assert.ok(!byKey[key].roles.viewer.privileges.includes('mn_recommendation_statistics:read'), key);
    }

    // the CMS element config lists setups and types for CMS editors
    assert.deepEqual(byKey.cms.roles.viewer.privileges, setupRead);
    assert.equal(byKey.cms.parent, null, 'merged into the core entry');
    for (const key of ['product', 'category']) {
        for (const privilege of setupRead) {
            assert.ok(byKey[key].roles.viewer.privileges.includes(privilege), `${key}.viewer: ${privilege}`);
        }
    }
});
