import { test } from 'node:test';
import assert from 'node:assert/strict';
import { installStorefront, fakeElement } from './shopware-stub.mjs';

const ROUTE = '/mn-recommendations/recently-viewed';
const PRODUCT_ID = '0190f1b2c3d4e5f6a7b8c9d0e1f2a3b4';
const CONSENT = { 'mn-recently-viewed': '1' };
const RESPONSES = {
    [`POST ${ROUTE}`]: { status: 204 },
    [`DELETE ${ROUTE}`]: { status: 204 },
};

function anchor(productId = null) {
    return fakeElement({
        attributes: {
            'data-mn-recently-viewed': 'true',
            'data-mn-recently-viewed-options': JSON.stringify({ productId, recordUrl: ROUTE, clearUrl: ROUTE }),
        },
    });
}

async function start(env, el) {
    env.document.body.appendChild(el);
    const { default: MnRecentlyViewed } = await import('../../src/Resources/app/storefront/src/mn-recently-viewed/mn-recently-viewed.plugin.js');
    const plugin = new MnRecentlyViewed(el, {}, 'MnRecentlyViewed');
    await plugin.pending;

    return plugin;
}

function sent(env) {
    return env.requests.map(({ method, url, body }) => [method, url, body]);
}

test('no request without the mn-recently-viewed consent cookie', async () => {
    const env = installStorefront({ cookies: { 'cookie-preference': '1', other: '1' }, responses: RESPONSES });

    await start(env, anchor(PRODUCT_ID));

    assert.deepEqual(env.requests, []);
});

test('an empty consent cookie is no consent', async () => {
    const env = installStorefront({ cookies: { 'mn-recently-viewed': '' }, responses: RESPONSES });

    await start(env, anchor(PRODUCT_ID));

    assert.deepEqual(env.requests, []);
});

test('a product page with consent POSTs the product id', async () => {
    const env = installStorefront({ cookies: CONSENT, responses: RESPONSES });
    let init = null;
    const original = globalThis.fetch;
    globalThis.fetch = (url, options) => {
        init = options;

        return original(url, options);
    };
    try {
        const plugin = await start(env, anchor(PRODUCT_ID));
        assert.equal(await plugin.pending, true);
    } finally {
        globalThis.fetch = original;
    }

    assert.deepEqual(sent(env), [['POST', ROUTE, `productId=${PRODUCT_ID}`]]);
    assert.equal(init.headers['X-Requested-With'], 'XMLHttpRequest');
    assert.equal(init.headers['Content-Type'], 'application/x-www-form-urlencoded');
    assert.equal(init.credentials, 'same-origin');
});

test('no POST on other pages, even with consent', async () => {
    const env = installStorefront({ cookies: CONSENT, responses: RESPONSES });

    await start(env, anchor(null));

    assert.deepEqual(env.requests, []);
});

test('revoking consent in the cookie configuration sends a DELETE', async () => {
    const env = installStorefront({ cookies: CONSENT, responses: RESPONSES });
    const plugin = await start(env, anchor(null));

    env.cookies.delete('mn-recently-viewed');
    env.publish('CookieConfiguration_Update', { 'mn-recently-viewed': false, other: true });
    assert.equal(await plugin.pending, true);

    assert.deepEqual(sent(env), [['DELETE', ROUTE, null]]);
});

test('revoking consent on a product page sends only the DELETE after the initial view', async () => {
    const env = installStorefront({ cookies: CONSENT, responses: RESPONSES });
    const plugin = await start(env, anchor(PRODUCT_ID));

    env.cookies.delete('mn-recently-viewed');
    env.publish('CookieConfiguration_Update', { 'mn-recently-viewed': false });
    await plugin.pending;

    assert.deepEqual(sent(env).map(([method]) => method), ['POST', 'DELETE']);
});

test('an update without the recently-viewed entry sends nothing', async () => {
    const env = installStorefront({ cookies: CONSENT, responses: RESPONSES });
    const plugin = await start(env, anchor(null));

    env.publish('CookieConfiguration_Update', { 'some-other-cookie': false });
    await plugin.pending;

    assert.deepEqual(env.requests, []);
});

test('giving consent on a product page records that product (R2: recording starts with it)', async () => {
    const env = installStorefront({ cookies: {}, responses: RESPONSES });
    const plugin = await start(env, anchor(PRODUCT_ID));
    assert.deepEqual(env.requests, [], 'nothing before consent');

    env.cookies.set('mn-recently-viewed', '1');
    env.publish('CookieConfiguration_Update', { 'mn-recently-viewed': true });
    await plugin.pending;

    assert.deepEqual(sent(env), [['POST', ROUTE, `productId=${PRODUCT_ID}`]]);
});

test('giving consent on another page sends nothing', async () => {
    const env = installStorefront({ cookies: {}, responses: RESPONSES });
    const plugin = await start(env, anchor(null));

    env.publish('CookieConfiguration_Update', { 'mn-recently-viewed': true });
    await plugin.pending;

    assert.deepEqual(env.requests, []);
});

test('a failed request is swallowed', async () => {
    const env = installStorefront({
        cookies: CONSENT,
        responses: { [`POST ${ROUTE}`]: () => { throw new Error('offline'); } },
    });

    const plugin = await start(env, anchor(PRODUCT_ID));

    assert.equal(await plugin.pending, false);
    assert.equal(env.requests.length, 1);
});
