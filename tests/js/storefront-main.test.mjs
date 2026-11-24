import { test } from 'node:test';
import assert from 'node:assert/strict';
import { installStorefront, fakeElement } from './shopware-stub.mjs';

test('main.js registers the storefront plugins on their selectors', async () => {
    const env = installStorefront();
    await import('../../src/Resources/app/storefront/src/main.js');

    assert.deepEqual(
        env.pluginManager.registered.map(({ name, selector }) => [name, selector]),
        [
            ['MnRecommendationTabs', '[data-mn-recommendation-tabs]'],
            ['MnRecommendationWidget', '[data-mn-recommendation-widget]'],
            ['MnRecentlyViewed', '[data-mn-recently-viewed]'],
            ['MnRecommendationTracking', '[data-mn-recommendation-tracking]'],
        ],
    );
});

test('the stub resolves storefront modules and answers requests', async () => {
    const env = installStorefront({
        cookies: { 'mn-recently-viewed': '1' },
        responses: { 'GET /widgets/mn-recommendations': { status: 204 }, 'POST /x': 'ok' },
    });
    const { default: CookieStorageHelper } = await import('src/helper/storage/cookie-storage.helper');
    const { default: HttpClient } = await import('src/service/http-client.service');
    const { default: Plugin } = await import('src/plugin-system/plugin.class');

    assert.equal(CookieStorageHelper.getItem('mn-recently-viewed'), '1');
    document.cookie = 'mn-recently-viewed=; max-age=0';
    assert.equal(CookieStorageHelper.getItem('mn-recently-viewed'), false);

    const response = await fetch('/widgets/mn-recommendations?setupId=1');
    assert.equal(response.status, 204);
    new HttpClient().post('/x', '{}', (body) => assert.equal(body, 'ok'));
    assert.deepEqual(env.requests.map(({ method, url }) => `${method} ${url}`), ['GET /widgets/mn-recommendations?setupId=1', 'POST /x']);
    await assert.rejects(fetch('/unknown'), /no response for GET \/unknown/);

    class Example extends Plugin {
        static options = { a: 1 };

        init() {
            this.started = true;
        }
    }
    const el = fakeElement({ attributes: { 'data-example': '', 'data-example-options': '{"b":2}' } });
    env.document.body.appendChild(el);
    const plugin = new Example(el, {}, 'Example');
    assert.equal(plugin.started, true);
    assert.deepEqual(plugin.options, { a: 1, b: 2 });
    assert.equal(document.querySelector('[data-example]'), el);

    let received = null;
    document.$emitter.subscribe('CookieConfiguration_Update', (event) => { received = event.detail; });
    env.publish('CookieConfiguration_Update', { 'mn-recently-viewed': false });
    assert.deepEqual(received, { 'mn-recently-viewed': false });

    el.remove();
    assert.equal(document.querySelector('[data-example]'), null);
});
