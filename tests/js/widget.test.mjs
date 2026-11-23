import { test } from 'node:test';
import assert from 'node:assert/strict';
import { installStorefront, fakeElement } from './shopware-stub.mjs';

const URL = '/widgets/mn-recommendations?placement=mn-recommendations&setupId=abc';

function placeholder(attributes = {}) {
    return fakeElement({
        attributes: {
            class: 'mn-recommendations-placeholder',
            'data-mn-recommendation-widget': 'true',
            'data-mn-recommendation-widget-options': JSON.stringify({ url: URL }),
            ...attributes,
        },
    });
}

async function start(env, el) {
    env.document.body.appendChild(el);
    const { default: MnRecommendationWidget } = await import('../../src/Resources/app/storefront/src/mn-recommendation-widget/mn-recommendation-widget.plugin.js');
    const plugin = new MnRecommendationWidget(el, {}, 'MnRecommendationWidget');
    await plugin.loading;

    return plugin;
}

test('a result replaces the placeholder and re-initialises the storefront plugins', async () => {
    const html = '<div class="mn-recommendations" data-mn-recommendation-setup="abc"><div data-product-slider="true"></div></div>';
    const env = installStorefront({ responses: { [`GET ${URL}`]: { status: 200, body: `\n${html}\n` } } });
    const el = placeholder();

    await start(env, el);

    assert.deepEqual(env.requests.map(({ method, url }) => `${method} ${url}`), [`GET ${URL}`]);
    assert.equal(el.innerHTML, html);
    assert.equal(el.removed, false);
    assert.equal(el.hasAttribute('data-mn-recommendation-widget'), false, 'not loaded again by a later initializePlugins()');
    assert.equal(env.pluginManager.initializeCalls, 1);
    assert.equal(document.querySelector('[data-mn-recommendation-widget]'), null);
});

test('initialises only the plugins inside the loaded content when the plugin manager can', async () => {
    const env = installStorefront({ responses: { [`GET ${URL}`]: '<div class="mn-recommendations"></div>' } });
    const initializedIn = [];
    window.PluginManager.initializePluginsInParentElement = (parent) => {
        initializedIn.push(parent);

        return Promise.resolve();
    };
    try {
        const el = placeholder();
        await start(env, el);

        assert.deepEqual(initializedIn, [el]);
        assert.equal(env.pluginManager.initializeCalls, 0);
    } finally {
        delete window.PluginManager.initializePluginsInParentElement;
    }
});

test('204 removes the placeholder', async () => {
    const env = installStorefront({ responses: { [`GET ${URL}`]: { status: 204 } } });
    const el = placeholder();

    await start(env, el);

    assert.equal(env.requests.length, 1);
    assert.equal(el.removed, true);
    assert.equal(el.innerHTML, '');
    assert.equal(env.pluginManager.initializeCalls, 0);
    assert.equal(document.querySelector('[data-mn-recommendation-widget]'), null);
});

test('an error response or a failed request removes the placeholder', async () => {
    for (const response of [{ status: 500, body: 'error' }, () => { throw new Error('offline'); }]) {
        const env = installStorefront({ responses: { [`GET ${URL}`]: response } });
        const el = placeholder();

        await start(env, el);

        assert.equal(el.removed, true);
        assert.equal(el.innerHTML, '');
    }
});

test('a placeholder requiring a missing consent cookie sends no request and removes itself', async () => {
    const env = installStorefront({ cookies: { other: '1' }, responses: {} });
    const el = placeholder({ 'data-mn-requires-cookie': 'mn-recently-viewed' });

    await start(env, el);

    assert.deepEqual(env.requests, []);
    assert.equal(el.removed, true);
});

test('a placeholder requiring a consent cookie loads when the cookie is set', async () => {
    const env = installStorefront({
        cookies: { 'mn-recently-viewed': '1' },
        responses: { [`GET ${URL}`]: '<div class="mn-recommendations"></div>' },
    });
    const el = placeholder({ 'data-mn-requires-cookie': 'mn-recently-viewed' });

    await start(env, el);

    assert.equal(env.requests.length, 1);
    assert.equal(el.removed, false);
    assert.equal(el.hasAttribute('data-mn-requires-cookie'), false);
});

test('the request is marked as XmlHttpRequest (the route only accepts XHR)', async () => {
    let headers = null;
    const env = installStorefront({ responses: { [`GET ${URL}`]: { status: 204 } } });
    const original = globalThis.fetch;
    globalThis.fetch = (url, init) => {
        headers = init.headers;

        return original(url, init);
    };
    try {
        await start(env, placeholder());
    } finally {
        globalThis.fetch = original;
    }

    assert.equal(headers['X-Requested-With'], 'XMLHttpRequest');
});
