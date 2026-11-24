/*
 * Storefront tracker (FEAT-0004 T3: R1, R2, R3, R4/R10 wiring, R23) with fake observers, a fake
 * clock and a fake sendBeacon. The beacon format is checked against the fixture the PHP parser
 * test reads too (tests/fixtures/tracking/beacon.json).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { installStorefront, installObservers, installBeacon, fakeElement } from './shopware-stub.mjs';

const PLUGIN = '../../src/Resources/app/storefront/src/mn-recommendation-tracking/mn-recommendation-tracking.plugin.js';
const FIXTURE = JSON.parse(readFileSync(new URL('../fixtures/tracking/beacon.json', import.meta.url), 'utf8'));

const TRACK_URL = '/mn-recommendations/track';
const A = '0190a6f1e3b37c0a9d5a8e3c2b1a0001';
const B = '0190a6f1e3b37c0a9d5a8e3c2b1a0002';
const P = '0190a6f1e3b37c0a9d5a8e3c2b1b0001';
const P2 = '0190a6f1e3b37c0a9d5a8e3c2b1b0002';

const el = (tag, attributes = {}, children = []) => fakeElement({ tag, attributes, children });

/** One item as rendered by recommendations.html.twig with core's product box. */
function item(productId, setupId, placement) {
    return el('div', {
        class: 'product-slider-item',
        'data-mn-recommendation-setup': setupId,
        'data-mn-recommendation-placement': placement,
        'data-mn-recommendation-type': 'ruleBased',
        'data-mn-recommendation-product': productId,
    }, [
        el('a', { class: 'product-image-link', href: `/detail/${productId}`, 'data-role': 'image' }, [el('img')]),
        el('a', { class: 'product-name', href: `/detail/${productId}`, 'data-role': 'name' }),
        el('a', { class: 'stretched-link', href: `/detail/${productId}`, 'data-role': 'stretched' }),
        el('a', { class: 'btn', href: `/detail/${productId}`, 'data-role': 'details' }, [el('span')]),
        el('a', { href: '/widgets/quickview', 'data-ajax-modal': 'true', 'data-role': 'ajax-modal' }),
        el('a', { href: '/detail/x', 'data-bs-toggle': 'modal', 'data-role': 'bs-modal' }),
        el('button', { class: 'product-wishlist-action', 'data-role': 'button' }),
        el('form', { class: 'buy-widget', action: '/checkout/line-item/add', 'data-role': 'form' }, [
            el('input', { name: `lineItems[${productId}][quantity]`, value: '3' }),
            el('button', { type: 'submit', 'data-role': 'buy' }),
        ]),
    ]);
}

/** A recommendation root (recommendations.html.twig). */
function recommendation({ setupId = A, placement = 'mn-recommendations', products = [P, P2] } = {}) {
    return el('div', {
        class: 'mn-recommendations cms-element-product-slider',
        'data-mn-recommendation-setup': setupId,
        'data-mn-recommendation-placement': placement,
        'data-mn-recommendation-type': 'ruleBased',
    }, [el('div', { class: 'product-slider-container' }, products.map((productId) => item(productId, setupId, placement)))]);
}

const find = (root, role) => root.querySelector(`[data-role="${role}"]`);

/** A store double recording every call. */
function spyStore() {
    const calls = [];

    return {
        calls,
        startPage: () => calls.push(['startPage']),
        record: (interaction) => calls.push(['record', interaction]),
        setConsent: (granted) => calls.push(['setConsent', granted]),
        hasConsent: () => false,
    };
}

/**
 * Starts the tracker on a page holding `content`, with mocked timers.
 *
 * @param {object} t the test context
 * @param {{ content?: object[], pageType?: string, beacon?: boolean|Function, store?: object|null, cookies?: object, responses?: object }} options
 *   store: a store double, or null for the real origin cookie on the fake document
 */
async function start(t, { content = [], pageType = 'product', beacon = true, store = spyStore(), cookies = {}, responses = { [`POST ${TRACK_URL}`]: { status: 204 } } } = {}) {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const env = installStorefront({ cookies, responses });
    const observers = installObservers();
    const sent = installBeacon(beacon);
    content.forEach((node) => env.document.body.appendChild(node));
    const mount = el('div', {
        hidden: '',
        'data-mn-recommendation-tracking': 'true',
        'data-mn-recommendation-tracking-options': JSON.stringify({ url: TRACK_URL, pageType }),
    });
    env.document.body.appendChild(mount);

    const { default: MnRecommendationTracking } = await import(PLUGIN);
    class Tracker extends MnRecommendationTracking {
        _createOriginStore() {
            return store ?? super._createOriginStore();
        }
    }
    new Tracker(mount, {}, 'MnRecommendationTracking');

    return {
        env,
        observers,
        sent,
        store,
        /** advances the clock in steps, so timers set by timers run too */
        tick(ms) {
            for (let left = ms; left > 0; left -= 100) {
                t.mock.timers.tick(Math.min(100, left));
            }
            if (ms === 0) {
                t.mock.timers.tick(0);
            }
        },
        /** every event sent so far, by sendBeacon or fetch, as [type, setup, placement, page type] */
        async events() {
            const bodies = [
                ...await Promise.all(sent.filter(({ accepted }) => accepted).map(({ url, data }) => {
                    assert.equal(url, TRACK_URL);
                    assert.equal(data.type, 'text/plain');

                    return data.text();
                })),
                ...env.requests.map(({ body }) => body),
            ];

            return bodies.flatMap((body) => JSON.parse(body).e.map(({ t: type, s, p, g }) => [type, s, p, g]));
        },
        dispatch: (type, target, extra = {}) => env.document.dispatchEvent({ type, target, button: 0, ...extra }),
    };
}

test('R1: half visible for 1 s counts one impression, sent after 3 s of quiet; away and back adds none', async (t) => {
    const root = recommendation();
    const page = await start(t, { content: [root] });

    page.observers.intersect(root, 0.5);
    page.tick(999);
    page.tick(3000);
    assert.deepEqual(await page.events(), [], 'not before 1 s');

    page.tick(1);
    assert.deepEqual(await page.events(), [], 'queued until 3 s of quiet');
    page.tick(3000);
    assert.deepEqual(await page.events(), [['i', A, 'mn-recommendations', 'product']]);

    page.observers.intersect(root, 0);
    page.observers.intersect(root, 1);
    page.tick(10000);
    assert.equal((await page.events()).length, 1, 'once per page view');
});

test('R1: 0.5 s, dropping below half and a hidden document interrupt the timer', async (t) => {
    const root = recommendation();
    const page = await start(t, { content: [root] });

    page.observers.intersect(root, 0.6);
    page.tick(500);
    page.observers.intersect(root, 0.4);
    page.tick(5000);
    assert.deepEqual(await page.events(), []);

    page.observers.intersect(root, 0.6);
    page.tick(900);
    page.env.document.visibilityState = 'hidden';
    page.env.document.dispatchEvent({ type: 'visibilitychange' });
    page.tick(5000);
    assert.deepEqual(await page.events(), []);

    // visible again: a new uninterrupted second counts; hiding the page sends at once
    page.env.document.visibilityState = 'visible';
    page.env.document.dispatchEvent({ type: 'visibilitychange' });
    page.tick(1000);
    page.env.document.visibilityState = 'hidden';
    page.env.document.dispatchEvent({ type: 'visibilitychange' });
    assert.deepEqual(await page.events(), [['i', A, 'mn-recommendations', 'product']]);
});

test('R1: a root taller than twice the viewport counts when it covers half of the viewport', async (t) => {
    const root = recommendation();
    const page = await start(t, { content: [root] });

    page.observers.intersect(root, 0.2, { boundingClientRect: { height: 2400 }, rootBounds: { height: 800 }, intersectionRect: { height: 400 } });
    page.tick(4000);

    assert.deepEqual(await page.events(), [['i', A, 'mn-recommendations', 'product']]);
});

test('R1: a root ten times the viewport counts at 0.06 of itself (0.6 of the viewport) for 1 s', async (t) => {
    const root = recommendation();
    const page = await start(t, { content: [root] });

    page.observers.intersect(root, 0.06, { boundingClientRect: { height: 8000 }, rootBounds: { height: 800 }, intersectionRect: { height: 480 } });
    page.tick(4000);

    assert.deepEqual(await page.events(), [['i', A, 'mn-recommendations', 'product']]);
});

test('removed roots are released (re-rendered off-canvas cart)', async (t) => {
    const root = recommendation({ setupId: B, placement: 'offcanvasCart' });
    const page = await start(t);
    page.env.document.body.appendChild(root);
    page.observers.mutate(root);
    page.tick(0);
    assert.equal(page.observers.observing(root), true);

    root.remove();
    page.observers.remove(root);
    page.tick(0);

    assert.equal(page.observers.observing(root), false);
});

test('R1: a tab pane counts only once shown; a root without products is not followed', async (t) => {
    const tabA = recommendation({ setupId: A });
    const tabB = recommendation({ setupId: B });
    const empty = recommendation({ setupId: B, placement: 'cart', products: [] });
    const page = await start(t, { content: [el('div', { class: 'tab-pane active' }, [tabA]), el('div', { class: 'tab-pane' }, [tabB]), empty] });

    // the hidden pane (display: none) never intersects
    page.observers.intersect(tabA, 1);
    page.observers.intersect(tabB, 0);
    page.tick(4000);
    assert.deepEqual(await page.events(), [['i', A, 'mn-recommendations', 'product']]);

    page.observers.intersect(tabA, 0);
    page.observers.intersect(tabB, 1);
    page.tick(4000);
    assert.deepEqual((await page.events())[1], ['i', B, 'mn-recommendations', 'product']);

    assert.equal(page.observers.observing(empty), false);
});

test('R1, R7: roots added later are picked up; the same key twice on one page counts once', async (t) => {
    const page = await start(t, { pageType: 'category' });
    // the widget fills a placeholder, an extension renders its placement, the off-canvas cart renders twice
    const filled = el('div', { class: 'mn-recommendations-placeholder', 'data-mn-recommendation-placement': 'mn-recommendations', 'data-mn-recommendation-setup': A }, [recommendation({ setupId: A })]);
    const offcanvas = recommendation({ setupId: B, placement: 'offcanvasCart' });
    const offcanvasAgain = recommendation({ setupId: B, placement: 'offcanvasCart' });
    const extension = recommendation({ setupId: A, placement: 'exampleCheckoutFinish' });
    for (const node of [filled, offcanvas, offcanvasAgain, extension]) {
        page.env.document.body.appendChild(node);
    }

    page.observers.mutate(filled, offcanvas, el('span'));
    page.observers.mutate(offcanvasAgain, extension);
    assert.equal(page.observers.observing(offcanvas), false, 'batched per frame');
    page.tick(0);

    const [root] = filled.children;
    assert.equal(page.observers.observing(filled), false, 'the placeholder itself is not a root');
    for (const target of [root, offcanvas, offcanvasAgain, extension]) {
        page.observers.intersect(target, 1);
    }
    page.tick(4000);

    assert.deepEqual(await page.events(), [
        ['i', A, 'mn-recommendations', 'category'],
        ['i', B, 'offcanvasCart', ''],
        ['i', A, 'exampleCheckoutFinish', ''],
    ]);
});

test('R2, R4: clicks and middle clicks on product links count and are remembered; modal links and buttons do not', async (t) => {
    const root = recommendation({ setupId: A, placement: 'cart' });
    const page = await start(t, { content: [root] });
    const [first] = root.querySelectorAll('[data-mn-recommendation-product]');

    for (const role of ['image', 'name', 'stretched', 'details']) {
        page.dispatch('click', find(first, role));
    }
    page.dispatch('click', find(first, 'image').children[0]);
    page.dispatch('auxclick', find(first, 'name'), { button: 1 });
    // not counted: right click, modal triggers, buttons, a click outside any recommendation
    page.dispatch('auxclick', find(first, 'name'), { button: 2 });
    page.dispatch('click', find(first, 'ajax-modal'));
    page.dispatch('click', find(first, 'bs-modal'));
    page.dispatch('click', find(first, 'button'));
    page.dispatch('click', find(first, 'buy'));
    page.dispatch('click', el('a', { href: '/elsewhere' }));

    const click = ['c', A, 'cart', ''];
    assert.deepEqual(await page.events(), [click, click, click, click, click, click], 'each sent at once');
    const recorded = { productId: P, setupId: A, placement: 'cart', pageType: '' };
    assert.deepEqual(page.store.calls.filter(([name]) => name === 'record'), Array(6).fill(['record', recorded]));
});

test('R3, R4: submitting an item form with quantity 3 counts one add to cart and records once', async (t) => {
    const root = recommendation();
    const page = await start(t, { content: [root], pageType: 'home' });
    const [, second] = root.querySelectorAll('[data-mn-recommendation-product]');

    page.dispatch('submit', find(second, 'form'));
    page.dispatch('submit', el('form'));

    assert.deepEqual(await page.events(), [['a', A, 'mn-recommendations', 'home']]);
    assert.deepEqual(page.store.calls.filter(([name]) => name === 'record'), [
        ['record', { productId: P2, setupId: A, placement: 'mn-recommendations', pageType: 'home' }],
    ]);
});

test('R4, R10: the origin store starts once per page view and follows the Statistics consent', async (t) => {
    const page = await start(t);
    assert.deepEqual(page.store.calls, [['startPage']]);

    page.env.publish('CookieConfiguration_Update', { 'mn-recently-viewed': true });
    page.env.publish('CookieConfiguration_Update', { 'mn-recommendation-statistics': true });
    page.env.publish('CookieConfiguration_Update', { 'mn-recommendation-statistics': false });
    window.dispatchEvent({ type: 'pageshow', persisted: false });
    window.dispatchEvent({ type: 'pageshow', persisted: true });

    assert.deepEqual(page.store.calls, [['startPage'], ['setConsent', true], ['setConsent', false], ['startPage']]);
});

test('R1: a bfcache restore is a new page view', async (t) => {
    const root = recommendation();
    const page = await start(t, { content: [root] });
    page.observers.intersect(root, 1);
    page.tick(1000);

    window.dispatchEvent({ type: 'pageshow', persisted: true });
    page.tick(4000);

    assert.equal((await page.events()).length, 2);
});

test('R4, R10: with the real origin cookie, a click writes it and revoking consent deletes it', async (t) => {
    const root = recommendation();
    const page = await start(t, { content: [root], store: null, cookies: { 'mn-recommendation-statistics': '1' } });

    page.dispatch('click', find(root.querySelector('[data-mn-recommendation-product]'), 'name'));
    assert.match(page.env.cookies.get('mn-recommendation-origins'), new RegExp(`^1~[0-9a-z]+~${P}\\.${A}\\.mn-recommendations\\.product\\.[0-9a-z]+$`));

    page.env.publish('CookieConfiguration_Update', { 'mn-recommendation-statistics': false });
    assert.equal(page.env.cookies.has('mn-recommendation-origins'), false);
});

test('R23: a refused beacon falls back to fetch; failures never throw or log', async (t) => {
    const errors = t.mock.method(console, 'error');
    const warnings = t.mock.method(console, 'warn');
    const root = recommendation();

    const refused = await start(t, { content: [root], beacon: false });
    refused.dispatch('click', find(root.querySelector('[data-mn-recommendation-product]'), 'name'));
    assert.deepEqual(refused.env.requests.map(({ method, url }) => `${method} ${url}`), [`POST ${TRACK_URL}`], 'sent with fetch');
    assert.deepEqual(await refused.events(), [['c', A, 'mn-recommendations', 'product']]);

    for (const failure of [{ beacon: false, responses: {} }, { beacon: () => { throw new Error('blocked'); }, responses: {} }]) {
        t.mock.timers.reset();
        const other = recommendation();
        const page = await start(t, { content: [other], ...failure });
        assert.doesNotThrow(() => page.dispatch('click', find(other.querySelector('[data-mn-recommendation-product]'), 'name')));
        page.observers.intersect(other, 1);
        page.tick(5000);
        await new Promise((resolve) => setImmediate(resolve));
    }

    assert.equal(errors.mock.callCount(), 0);
    assert.equal(warnings.mock.callCount(), 0);
});

test('fixture: the tracker writes the beacon bodies of every valid sample', async () => {
    const { formatBeacon, beaconBodies } = await import(PLUGIN);

    for (const sample of FIXTURE.valid) {
        const events = sample.expected;
        const written = JSON.parse(formatBeacon(events));
        assert.deepEqual(written, { v: 1, e: events.map(({ type, setupId, placement, pageType }) => ({ t: type, s: setupId, p: placement, g: pageType })) }, sample.name);
        // the samples written in canonical form (lowercase ids, page type as sent) are byte-identical
        if (JSON.stringify(sample.body.e) === JSON.stringify(written.e)) {
            assert.equal(formatBeacon(events), JSON.stringify(sample.body), sample.name);
        }
    }

    const tooMany = FIXTURE.invalid.find((sample) => sample.name === 'more than 50 events');
    const events = tooMany.body.e.map(({ t, s, p, g }) => ({ type: t, setupId: s, placement: p, pageType: g }));
    const bodies = beaconBodies(events);
    assert.deepEqual(bodies.map((body) => JSON.parse(body).e.length), [50, events.length - 50]);
    assert.ok(bodies.every((body) => Buffer.byteLength(body) <= 16 * 1024));
});
