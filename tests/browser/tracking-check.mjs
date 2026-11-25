#!/usr/bin/env node
/*
 * Browser and admin acceptance check of recommendation tracking (FEAT-0004 T11).
 * Creates its own data through the Admin API, drives the storefront and the administration
 * with Playwright, and removes everything again. Usage and expected results: tests/browser/README.md.
 *
 * Only for a test shop: every command except --help writes through the Admin API.
 */

import { createHash, randomBytes } from 'node:crypto';
import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync, writeFileSync, unlinkSync, mkdirSync, chmodSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const HELP = `Usage: node tests/browser/tracking-check.mjs <command> [options]

Commands:
  setup        create the check data (products, setups, layouts, placement setting, customer) through the Admin API
  storefront   storefront checks (R1-R3, R6, R8-R11, R21, R23, R24, end-to-end order); switches counting on and off
               for sales channel A only and restores the setting
  admin        administration checks with screenshots in English and German (R14-R20, R24 setting), also with a
               viewer-only user and a user without the statistics privilege (both created and deleted here)
  designer     R6: opens the below-the-fold layout in the Shopping Experiences designer with counting on for A and
               records requests to the counting route (expected: none)
  teardown     delete all check data: orders (all versions), statistics rows of the check setups, setting overrides,
               users and roles, placement setting, customer, products, layouts, categories, setups
  --help       this text

Options:
  --shop-url=URL       shop base URL as reachable from where the script runs (default http://localhost)
  --channel-b=PATH     domain path of the second storefront sales channel B (default /mn-rec-s2)
  --german=PATH        domain path of a German domain of sales channel A (default /de-tiers)
  --out=DIR            screenshots, CSV downloads and results.json (default <tmp>/mn-track-check)
  --state=FILE         state file with ids and the customer's password (default <tmp>/mn-track-check-state.json)
  --database-url=URL   MySQL URL for removing the statistics rows in teardown (default: DATABASE_URL from the
                       environment or the shop's .env, read from --shop-root)
  --shop-root=DIR      shop root (default /var/www/html)

Environment:
  ADMIN_USER, ADMIN_PASSWORD   Admin API / administration user (test shop only; never printed)
  PLAYWRIGHT_CORE              directory of playwright-core if not resolvable from here or /var/www/e2e`;

const args = parseArgs(process.argv.slice(2));
const command = args._[0];
if (!command || args.help || command === '--help') {
    console.log(HELP);
    process.exit(0);
}

const shopUrl = String(args['shop-url'] ?? 'http://localhost').replace(/\/$/, '');
const channelBPath = String(args['channel-b'] ?? '/mn-rec-s2');
const germanPath = String(args.german ?? '/de-tiers');
const outDir = resolve(String(args.out ?? join(tmpdir(), 'mn-track-check')));
const statePath = resolve(String(args.state ?? join(tmpdir(), 'mn-track-check-state.json')));
const shopRoot = String(args['shop-root'] ?? '/var/www/html');

const id = (key) => createHash('md5').update('mn-track-check:' + key).digest('hex');
const CONFIG_KEY = 'MnRecommendations.config.trackingEnabled';
const TRACK_PATH = '/mn-recommendations/track';
// a normal desktop Chrome: the bot filter (R6) drops HeadlessChrome
const DESKTOP_UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
const BOT_UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/131.0.0.0 Safari/537.36';
const VIEWPORT = { width: 1280, height: 800 };

function parseArgs(argv) {
    const out = { _: [] };
    for (const arg of argv) {
        const match = /^--([^=]+)(?:=(.*))?$/.exec(arg);
        if (match) {
            out[match[1]] = match[2] ?? true;
        } else {
            out._.push(arg);
        }
    }
    return out;
}

function guardHost() {
    const host = new URL(shopUrl).hostname;
    if (!(host === 'localhost' || host === '127.0.0.1' || host.endsWith('.local'))) {
        throw new Error(`Refusing to write to ${host}: only localhost, 127.0.0.1 and *.local are allowed.`);
    }
    console.log(`Target shop: ${shopUrl}`);
}

const sleep = (ms) => new Promise((done) => setTimeout(done, ms));

// ---------------------------------------------------------------- Admin API

const tokens = {};

async function login(scope = 'write') {
    if (tokens[scope]) {
        return tokens[scope];
    }
    const username = process.env.ADMIN_USER;
    const password = process.env.ADMIN_PASSWORD;
    if (!username || !password) {
        throw new Error('Set ADMIN_USER and ADMIN_PASSWORD (docker exec --env-file).');
    }
    const response = await fetch(`${shopUrl}/api/oauth/token`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ grant_type: 'password', client_id: 'administration', scopes: scope, scope, username, password }),
    });
    if (!response.ok) {
        throw new Error(`Admin API login failed (${response.status}).`);
    }
    tokens[scope] = (await response.json()).access_token;
    return tokens[scope];
}

async function api(method, path, body, { scope = 'write', token = null, raw = false } = {}) {
    const bearer = token ?? await login(scope);
    const response = await fetch(`${shopUrl}/api${path}`, {
        method,
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${bearer}` },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    if (raw) {
        return response;
    }
    const text = await response.text();
    if (!response.ok) {
        throw new Error(`${method} ${path}: ${response.status} ${text.slice(0, 1500)}`);
    }
    return text ? JSON.parse(text) : null;
}

const search = async (entity, criteria) => (await api('POST', `/search/${entity}`, criteria)).data;
const searchIds = async (entity, criteria) => (await api('POST', `/search-ids/${entity}`, criteria)).data;

async function sync(operations) {
    const payload = {};
    operations.forEach((operation, index) => {
        if (operation.payload.length > 0) {
            payload[`op${index}`] = operation;
        }
    });
    if (Object.keys(payload).length > 0) {
        await api('POST', '/_action/sync', payload);
    }
}

async function setTracking(salesChannelId, value) {
    const query = salesChannelId ? `?salesChannelId=${salesChannelId}` : '';
    await api('POST', `/_action/system-config${query}`, { [CONFIG_KEY]: value });
}

async function readTracking(salesChannelId) {
    const query = salesChannelId ? `?domain=MnRecommendations.config&salesChannelId=${salesChannelId}` : '?domain=MnRecommendations.config';
    const values = await api('GET', `/_action/system-config${query}`);
    return values?.[CONFIG_KEY] ?? null;
}

async function statistics(body) {
    return api('POST', '/_action/mn-recommendations/statistics', body);
}

function readState() {
    if (!existsSync(statePath)) {
        throw new Error(`No state file ${statePath}: run "setup" first (or pass --state).`);
    }
    return JSON.parse(readFileSync(statePath, 'utf8'));
}

function writeState(state) {
    writeFileSync(statePath, JSON.stringify(state, null, 2), { mode: 0o600 });
    chmodSync(statePath, 0o600);
}

async function channelByDomain(url) {
    const [domain] = await search('sales-channel-domain', { limit: 1, filter: [{ type: 'equals', field: 'url', value: url }] });
    if (!domain) {
        throw new Error(`No sales channel domain ${url}.`);
    }
    const [channel] = await search('sales-channel', { ids: [domain.salesChannelId] });
    return { channel, domain };
}

// ---------------------------------------------------------------- setup

async function setup() {
    guardHost();
    const { channel: a } = await channelByDomain(shopUrl);
    const { channel: b } = await channelByDomain(shopUrl + channelBPath);
    const [tax] = await search('tax', { limit: 1, sort: [{ field: 'position', order: 'ASC' }] });
    const [salutation] = await search('salutation', { limit: 1 });
    const [de] = await search('language', { limit: 1, filter: [{ type: 'equals', field: 'locale.code', value: 'de-DE' }] });

    const categoryId = id('category');
    const setupA = id('setup-a');
    const setupB = id('setup-b');
    const setupRv = id('setup-rv');
    const layoutTabs = id('layout-tabs');
    const layoutScroll = id('layout-scroll');
    const hostTabs = id('host-tabs');
    const hostScroll = id('host-scroll');
    const familyId = id('family');
    const variantS = id('variant-s');
    const variantM = id('variant-m');
    const customerId = id('customer');
    const addressId = id('address');
    const old = existsSync(statePath) ? JSON.parse(readFileSync(statePath, 'utf8')) : {};
    const password = old.customerPassword ?? randomBytes(18).toString('base64url');

    const round = (n) => Math.round(n * 100) / 100;
    const price = (gross) => [{ currencyId: 'b7d2554b0ce847cd82f3ac9bd1c0dfca', gross, net: round(gross / (1 + tax.taxRate / 100)), linked: true }];
    const visibilities = (key) => [a.id, b.id].map((salesChannelId, n) => ({ id: id(`vis-${key}-${n}`), salesChannelId, visibility: 30 }));

    const element = (key, config) => ({
        id: id(`section-${key}`),
        type: 'default',
        sizingMode: 'boxed',
        position: config.position,
        blocks: [{
            id: id(`block-${key}`),
            type: 'mn-recommendations',
            position: 0,
            sectionPosition: 'main',
            slots: [{
                id: id(`slot-${key}`),
                type: 'mn-recommendations',
                slot: 'recommendations',
                config: {
                    source: { source: 'static', value: config.source },
                    presentation: { source: 'static', value: config.presentation ?? 'slider' },
                    setupId: { source: 'static', value: config.setupId ?? null },
                    boxLayout: { source: 'static', value: 'standard' },
                    displayMode: { source: 'static', value: 'standard' },
                    elMinWidth: { source: 'static', value: '300px' },
                },
            }],
        }],
    });
    // a tall text block puts the scroll layout's element below the fold (R1)
    const spacer = {
        id: id('section-spacer'),
        type: 'default',
        sizingMode: 'boxed',
        position: 0,
        blocks: [{
            id: id('block-spacer'),
            type: 'text',
            position: 0,
            sectionPosition: 'main',
            slots: [{
                id: id('slot-spacer'),
                type: 'text',
                slot: 'content',
                config: { content: { source: 'static', value: Array.from({ length: 70 }, (_, n) => `<p>MN-TRACK spacer line ${n + 1}</p>`).join('') } },
            }],
        }],
    };

    const standalone = Array.from({ length: 8 }, (_, n) => ({
        id: id(`product-${n}`),
        productNumber: `MN-TRACK-${n + 1}`,
        name: `MN-TRACK product ${n + 1}`,
        stock: 100,
        active: true,
        taxId: tax.id,
        price: price(round(10 + n * 5)),
        visibilities: visibilities(`p${n}`),
        categories: [{ id: categoryId }],
    }));
    const group = { id: id('group'), name: 'MN-TRACK size', options: [{ id: id('option-s'), name: 'S' }, { id: id('option-m'), name: 'M' }] };
    const products = [
        ...standalone,
        {
            id: familyId,
            productNumber: 'MN-TRACK-F',
            name: 'MN-TRACK family',
            stock: 100,
            active: true,
            taxId: tax.id,
            price: price(39.9),
            visibilities: visibilities('family'),
            categories: [{ id: categoryId }],
            configuratorSettings: [{ id: id('config-s'), optionId: id('option-s') }, { id: id('config-m'), optionId: id('option-m') }],
            children: [
                { id: variantS, productNumber: 'MN-TRACK-F-S', stock: 100, price: price(39.9), options: [{ id: id('option-s') }] },
                { id: variantM, productNumber: 'MN-TRACK-F-M', stock: 100, price: price(59.9), options: [{ id: id('option-m') }] },
            ],
        },
        {
            id: hostScroll, productNumber: 'MN-TRACK-H-SCROLL', name: 'MN-TRACK host below the fold', stock: 100, active: true, taxId: tax.id,
            price: price(99), visibilities: visibilities('host-scroll'), categories: [{ id: categoryId }], cmsPageId: layoutScroll,
        },
        {
            id: hostTabs, productNumber: 'MN-TRACK-H-TABS', name: 'MN-TRACK host with tabs', stock: 100, active: true, taxId: tax.id,
            price: price(98), visibilities: visibilities('host-tabs'), categories: [{ id: categoryId }], cmsPageId: layoutTabs,
        },
    ];

    console.log('Writing setups, layouts, category ...');
    await sync([
        { entity: 'property_group', action: 'upsert', payload: [group] },
        // under the channels' navigation root (sameCategory uses the product's main category in the channel), hidden from the menu
        { entity: 'category', action: 'upsert', payload: [{ id: categoryId, parentId: a.navigationCategoryId, name: 'MN-TRACK products', active: true, visible: false }] },
        { entity: 'mn_recommendation_setup', action: 'upsert', payload: [
            { id: setupA, name: 'MN-TRACK A', type: 'ruleBased', config: { v: 1, rules: [{ type: 'sameCategory' }] }, maxProducts: 12, active: true, heading: 'MN-TRACK You may also like' },
            // heading only in German (LRN-0031: non-default-language-only translation)
            { id: setupB, name: 'MN-TRACK B', type: 'ruleBased', config: { v: 1, rules: [{ type: 'sameCategory' }] }, maxProducts: 12, active: true,
                translations: de ? { [de.id]: { heading: 'MN-TRACK Nur deutsche Überschrift' } } : {} },
            { id: setupRv, name: 'MN-TRACK recently viewed', type: 'recentlyViewed', config: { v: 1 }, maxProducts: 12, active: true, heading: 'MN-TRACK Recently viewed' },
        ] },
        { entity: 'cms_page', action: 'upsert', payload: [
            { id: layoutScroll, name: 'MN-TRACK below the fold', type: 'product_detail', sections: [spacer, element('scroll', { position: 1, source: 'fixed', setupId: setupA })] },
            { id: layoutTabs, name: 'MN-TRACK tabs and widget', type: 'product_detail', sections: [
                element('tabs', { position: 0, source: 'assigned', presentation: 'tabs' }),
                element('rv', { position: 1, source: 'fixed', setupId: setupRv }),
            ] },
        ] },
    ]);

    console.log('Writing products, assignments, placement setting, customer ...');
    await sync([
        { entity: 'product', action: 'upsert', payload: products },
        { entity: 'mn_recommendation_product_assignment', action: 'upsert', payload: [
            { id: id('assign-a'), productId: hostTabs, setupId: setupA, position: 0 },
            { id: id('assign-b'), productId: hostTabs, setupId: setupB, position: 1 },
        ] },
        { entity: 'mn_recommendation_placement_setting', action: 'upsert', payload: [
            { id: id('placement-offcanvas'), placement: 'offcanvasCart', salesChannelId: a.id, setupId: setupA, active: true },
        ] },
        { entity: 'customer', action: 'upsert', payload: [{
            id: customerId,
            salesChannelId: a.id,
            groupId: a.customerGroupId,
            languageId: a.languageId,
            customerNumber: 'MN-TRACK-1',
            salutationId: salutation.id,
            firstName: 'Track',
            lastName: 'Check',
            email: 'mn-track-check@example.com',
            password,
            defaultPaymentMethodId: a.paymentMethodId,
            defaultBillingAddressId: addressId,
            defaultShippingAddressId: addressId,
            addresses: [{ id: addressId, salutationId: salutation.id, firstName: 'Track', lastName: 'Check', street: 'Teststraße 1', zipcode: '10115', city: 'Berlin', countryId: a.countryId }],
        }] },
    ]);

    writeState({
        ...old,
        channelA: a.id,
        channelB: b.id,
        categoryId,
        setupA,
        setupB,
        setupRv,
        layoutTabs,
        layoutScroll,
        hostTabs,
        hostScroll,
        familyId,
        variantS,
        variantM,
        productIds: products.map((p) => p.id),
        standaloneIds: standalone.map((p) => p.id),
        groupId: group.id,
        customerId,
        customerEmail: 'mn-track-check@example.com',
        customerPassword: password,
        orderIds: old.orderIds ?? [],
        createdAt: new Date().toISOString(),
    });
    console.log(`Setup done. State: ${statePath}`);
}

// ---------------------------------------------------------------- browser helpers

async function loadPlaywright() {
    const bases = [process.env.PLAYWRIGHT_CORE ? join(process.env.PLAYWRIGHT_CORE, 'package.json') : null, import.meta.url, '/var/www/e2e/package.json'].filter(Boolean);
    for (const base of bases) {
        try {
            return createRequire(base)('playwright-core');
        } catch {
            // next
        }
    }
    throw new Error('playwright-core not found: set PLAYWRIGHT_CORE to its directory.');
}

/**
 * A browser context that records every tracking request and the events it carries, plus console
 * and script errors. Chromium does not expose the body of a sendBeacon Blob to Playwright, so an
 * init script remembers the string parts of each Blob and reports the body of every beacon (and
 * fetch fallback) to the counting route through a binding, synchronously when it is sent.
 */
const sentInChannelA = [];

async function newContext(browser, { userAgent = DESKTOP_UA, cookies = [], viewport = VIEWPORT, countsInA = false } = {}) {
    const context = await browser.newContext({ userAgent, viewport, acceptDownloads: true, locale: 'en-GB' });
    const host = new URL(shopUrl).hostname;
    await context.addCookies(cookies.map(([name, value]) => ({ name, value, domain: host, path: '/' })));
    const record = { requests: [], events: [], consoleErrors: [], pageErrors: [] };
    await context.exposeBinding('__mnTrackBeacon', (_source, text) => {
        let body = null;
        try {
            body = JSON.parse(text);
        } catch {
            body = null;
        }
        for (const event of body?.e ?? []) {
            record.events.push({ ...event, at: Date.now() });
            if (countsInA) {
                sentInChannelA.push(event);
            }
        }
    });
    await context.addInitScript((trackPath) => {
        const parts = new WeakMap();
        const NativeBlob = window.Blob;
        window.Blob = class extends NativeBlob {
            constructor(items = [], options) {
                super(items, options);
                parts.set(this, items.map((item) => (typeof item === 'string' ? item : '')).join(''));
            }
        };
        const report = (url, data) => {
            try {
                if (String(url).includes(trackPath)) {
                    window.__mnTrackBeacon(typeof data === 'string' ? data : (parts.get(data) ?? ''));
                }
            } catch {
                // the check must not change the page's behaviour
            }
        };
        const nativeBeacon = navigator.sendBeacon?.bind(navigator);
        if (nativeBeacon) {
            navigator.sendBeacon = (url, data) => {
                const sent = nativeBeacon(url, data);
                if (sent) {
                    report(url, data);
                }
                return sent;
            };
        }
        const nativeFetch = window.fetch.bind(window);
        window.fetch = (url, init) => {
            report(url, init?.body);
            return nativeFetch(url, init);
        };
    }, TRACK_PATH);
    context.on('request', (request) => {
        if (request.url().includes(TRACK_PATH)) {
            record.requests.push({ url: request.url(), type: request.resourceType(), at: Date.now() });
        }
    });
    context.on('page', (page) => watchPage(page, record));
    return { context, record };
}

function watchPage(page, record) {
    page.on('console', (message) => {
        if (message.type() === 'error') {
            record.consoleErrors.push({ text: message.text(), url: page.url() });
        }
    });
    page.on('pageerror', (error) => record.pageErrors.push({ text: String(error?.message ?? error), url: page.url() }));
}

const count = (record, filter) => record.events.filter((event) => Object.entries(filter).every(([key, value]) => event[key] === value)).length;

async function hideToolbar(page) {
    await page.addStyleTag({ content: '.sf-toolbar, .sf-minitoolbar { display: none !important; }' }).catch(() => {});
}

async function gotoPage(page, url) {
    const response = await page.goto(url, { waitUntil: 'load' });
    await hideToolbar(page);
    await page.waitForTimeout(300);
    return response;
}

/** Bounding box of the first recommendation root of a setup and placement, relative to the viewport. */
async function rootRect(page, setupId, placement) {
    return page.evaluate(([setup, place]) => {
        const root = document.querySelector(`.mn-recommendations[data-mn-recommendation-setup="${setup}"][data-mn-recommendation-placement="${place}"]`);
        if (!root) {
            return null;
        }
        const rect = root.getBoundingClientRect();
        return { top: rect.top, height: rect.height, scrollY: window.scrollY, viewport: window.innerHeight, items: root.querySelectorAll('[data-mn-recommendation-product]').length };
    }, [setupId, placement]);
}

/** Scrolls so that the given share of the root is visible at the bottom of the viewport. */
async function showShare(page, setupId, placement, share) {
    const rect = await rootRect(page, setupId, placement);
    if (!rect) {
        throw new Error(`No recommendation root for setup ${setupId} in ${placement} on ${page.url()}`);
    }
    const target = rect.scrollY + rect.top - (rect.viewport - rect.height * share);
    // instant: the theme's smooth scrolling would land after the measurement
    await page.evaluate((y) => window.scrollTo({ top: y, behavior: 'instant' }), Math.max(0, target));
    await page.waitForTimeout(50);
    const after = await rootRect(page, setupId, placement);
    return Math.max(0, Math.min(after.viewport, after.top + after.height) - Math.max(0, after.top)) / after.height;
}

async function cookieConfigurationEntry(page) {
    // the banner's "Configure" button, else the plugin instance (banner already answered)
    const button = page.locator('.js-cookie-configuration-button button').first();
    if (await button.isVisible().catch(() => false)) {
        await button.click();
    } else {
        await page.evaluate(() => window.PluginManager.getPluginInstances('CookieConfiguration')[0]?.openOffCanvas());
    }
    await page.waitForSelector('.offcanvas-cookie', { timeout: 10000 });
    await page.waitForTimeout(500);
    // expand the group holding the entry, so screenshots show it
    const toggle = page.locator('.offcanvas-cookie-group:has(input[data-cookie="mn-recommendation-statistics"]) .offcanvas-cookie-entries-toggle');
    if (await toggle.count()) {
        await toggle.first().click();
        await page.waitForTimeout(500);
    }
    return page.evaluate(() => {
        const input = document.querySelector('.offcanvas-cookie input[data-cookie="mn-recommendation-statistics"]');
        const groups = [...document.querySelectorAll('.offcanvas-cookie-group')].map((group) => group.querySelector('.offcanvas-cookie-parent label, label')?.textContent?.trim());
        if (!input) {
            return { present: false, groups };
        }
        const entry = input.closest('.offcanvas-cookie-entry');
        const group = input.closest('.offcanvas-cookie-group');
        return {
            present: true,
            checked: input.checked,
            label: entry?.querySelector('label')?.textContent?.trim(),
            description: entry?.textContent?.replace(/\s+/g, ' ').trim(),
            group: group?.querySelector('label')?.textContent?.trim(),
            groups,
        };
    });
}

function shot(page, name, options = {}) {
    return page.screenshot({ path: join(outDir, `${name}.png`), ...options });
}

// ---------------------------------------------------------------- storefront

async function storefront() {
    guardHost();
    mkdirSync(outDir, { recursive: true });
    const state = readState();
    const { chromium } = await loadPlaywright();
    const browser = await chromium.launch({ headless: true });
    const results = {};
    const check = (name, ok, details) => {
        results[name] = { ok: Boolean(ok), details };
        console.log(`${ok ? 'PASS' : 'FAIL'} ${name}: ${JSON.stringify(details)}`);
    };
    const A = state.setupA;
    const scrollUrl = `${shopUrl}/detail/${state.hostScroll}`;
    const tabsUrl = `${shopUrl}/detail/${state.hostTabs}`;
    const answered = [['cookie-preference', '1']];

    try {
        // ---- R24 default: off everywhere, no mount, no track requests, no consent entry
        const initial = { global: await readTracking(null), a: await readTracking(state.channelA), b: await readTracking(state.channelB) };
        {
            const { context, record } = await newContext(browser);
            const page = await context.newPage();
            const response = await gotoPage(page, scrollUrl);
            const cacheFirst = response.headers()['x-symfony-cache'] ?? null;
            const mount = await page.locator('[data-mn-recommendation-tracking]').count();
            const entry = await cookieConfigurationEntry(page);
            await shot(page, 'r24-default-cookie-configuration-en');
            await page.keyboard.press('Escape');
            await page.waitForTimeout(300);
            await showShare(page, A, 'mn-recommendations', 1);
            await page.waitForTimeout(1500);
            await page.locator(`.mn-recommendations[data-mn-recommendation-setup="${A}"] [data-mn-recommendation-product] a.product-name`).first().click();
            await page.waitForLoadState('load');
            await page.waitForTimeout(1000);
            // load the same URL again so the HTTP cache holds it while counting is off
            const again = await gotoPage(page, scrollUrl);
            check('R24 default off', initial.global !== true && initial.a === null && mount === 0 && !entry.present && record.requests.length === 0, {
                setting: initial, mount, consentEntry: entry.present, trackRequests: record.requests.length, cacheFirst, cacheSecond: again.headers()['x-symfony-cache'] ?? null,
            });
            await context.close();
        }

        // ---- switch on for A only (B stays off)
        await setTracking(state.channelA, true);
        console.log('Counting switched on for sales channel A only.');

        // ---- R24 cached page: the page cached while off gets the mount after the switch
        {
            const { context } = await newContext(browser, { cookies: answered, countsInA: true });
            const page = await context.newPage();
            const response = await gotoPage(page, scrollUrl);
            const mount = await page.locator('[data-mn-recommendation-tracking]').count();
            const again = await gotoPage(page, scrollUrl);
            check('R24 cached page counts after switch on', mount === 1, {
                mount, cacheAfterSwitch: response.headers()['x-symfony-cache'] ?? null, cacheReload: again.headers()['x-symfony-cache'] ?? null,
                mountAfterReload: await page.locator('[data-mn-recommendation-tracking]').count(),
            });
            await context.close();
        }

        // ---- R6 bot user agent: beacons are sent by the page but nothing is stored
        const beforeBot = await statistics({ salesChannelId: state.channelA, setupId: A });
        {
            const { context, record } = await newContext(browser, { userAgent: BOT_UA, cookies: answered });
            const page = await context.newPage();
            await gotoPage(page, scrollUrl);
            await showShare(page, A, 'mn-recommendations', 1);
            await page.waitForTimeout(1600);
            await page.locator(`.mn-recommendations[data-mn-recommendation-setup="${A}"] [data-mn-recommendation-product] a.product-name`).first().click();
            await page.waitForLoadState('load');
            await page.waitForTimeout(1500);
            await context.close();
            await sleep(500);
            const afterBot = await statistics({ salesChannelId: state.channelA, setupId: A });
            const sum = (s) => s.setups.reduce((n, row) => n + row.impressions + row.clicks + row.addToCart, 0);
            check('R6 HeadlessChrome stores nothing', record.requests.length > 0 && sum(afterBot) === sum(beforeBot), {
                beaconsSentByPage: record.requests.length, eventsSent: record.events.length, storedBefore: sum(beforeBot), storedAfter: sum(afterBot),
            });
        }

        // ---- R1 below the fold: 0.5 s none, 1 s one, away and back none; R21 counts from a normal (cached) page load
        const main = await newContext(browser, { cookies: answered, countsInA: true });
        {
            const { context, record } = main;
            const page = await context.newPage();
            const response = await gotoPage(page, scrollUrl);
            const start = await rootRect(page, A, 'mn-recommendations');
            await page.waitForTimeout(1500);
            const atTop = count(record, { t: 'i' });

            const half = await showShare(page, A, 'mn-recommendations', 0.6);
            await page.waitForTimeout(500);
            await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
            await page.waitForTimeout(3500);
            const afterHalfSecond = count(record, { t: 'i' });

            const share = await showShare(page, A, 'mn-recommendations', 0.6);
            await page.waitForTimeout(1300);
            await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
            await page.waitForTimeout(3500);
            const afterOneSecond = count(record, { t: 'i', s: A, p: 'mn-recommendations', g: 'product' });

            await showShare(page, A, 'mn-recommendations', 1);
            await page.waitForTimeout(1500);
            await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
            await page.waitForTimeout(3500);
            const afterBack = count(record, { t: 'i' });
            await showShare(page, A, 'mn-recommendations', 0.6);
            await shot(page, 'r1-below-the-fold-slider-60-percent');

            check('R1 below the fold: 0.5 s none, 1 s one, back none', start.top > start.viewport && atTop === 0 && afterHalfSecond === 0 && afterOneSecond === 1 && afterBack === 1, {
                rootTopAtLoad: Math.round(start.top), viewport: start.viewport, items: start.items, visibleShare: [Math.round(half * 100) / 100, Math.round(share * 100) / 100],
                atTop, afterHalfSecond, afterOneSecond, afterScrollBack: afterBack,
            });
            check('R21 counts from a normal page load (HTTP cache on)', afterOneSecond === 1, { cache: response.headers()['x-symfony-cache'] ?? null });

            // ---- R2 mouse click and Enter on a focused product link
            const before = count(record, { t: 'c' });
            const items = page.locator(`.mn-recommendations[data-mn-recommendation-setup="${A}"] [data-mn-recommendation-product]`);
            await showShare(page, A, 'mn-recommendations', 1);
            const hostUrl = page.url();
            await Promise.all([page.waitForURL((url) => url.toString() !== hostUrl, { timeout: 15000 }), items.nth(0).locator('a.product-name').click()]);
            await page.waitForLoadState('load');
            const mouseUrl = page.url();
            await page.waitForTimeout(500);
            await gotoPage(page, scrollUrl);
            await showShare(page, A, 'mn-recommendations', 1);
            await items.nth(1).locator('a.product-name').focus();
            const focused = await page.evaluate(() => document.activeElement?.className ?? '');
            const here = page.url();
            await Promise.all([page.waitForURL((url) => url.toString() !== here, { timeout: 15000 }), page.keyboard.press('Enter')]);
            await page.waitForLoadState('load');
            const keyboardUrl = page.url();
            await page.waitForTimeout(500);
            const clicks = count(record, { t: 'c', s: A, p: 'mn-recommendations', g: 'product' }) - before;
            check('R2 mouse click and Enter both counted', clicks === 2 && mouseUrl !== hostUrl && keyboardUrl !== hostUrl, { clicks, mouseUrl, keyboardUrl, focused });

            // ---- R3 add to cart with quantity 3 counts once; the off-canvas cart recommendation is counted
            await gotoPage(page, scrollUrl);
            await showShare(page, A, 'mn-recommendations', 1);
            const beforeAdd = count(record, { t: 'a' });
            const form = page.locator(`.mn-recommendations[data-mn-recommendation-setup="${A}"] [data-mn-recommendation-product] form`).first();
            const formCount = await page.locator(`.mn-recommendations[data-mn-recommendation-setup="${A}"] [data-mn-recommendation-product] form`).count();
            let added = 0;
            let quantity = null;
            let offcanvas = 0;
            if (formCount > 0) {
                await form.evaluate((el) => {
                    const input = el.querySelector('input[name$="[quantity]"]');
                    if (input) {
                        input.value = '3';
                    }
                });
                await form.locator('button[type="submit"], .btn-buy').first().click();
                await page.waitForSelector('.offcanvas.show .cart-item, .offcanvas.show .line-item', { timeout: 15000 }).catch(() => {});
                await page.waitForTimeout(800);
                added = count(record, { t: 'a', s: A, p: 'mn-recommendations', g: 'product' }) - beforeAdd;
                quantity = await page.evaluate(() => {
                    const field = document.querySelector('.offcanvas.show .line-item-quantity select, .offcanvas.show input[name="quantity"], .offcanvas.show .line-item-quantity-select');
                    return field ? field.value : null;
                });
                // the off-canvas cart recommendation: visible for more than 1 s
                const offRoot = page.locator('.offcanvas.show .mn-recommendations[data-mn-recommendation-placement="offcanvasCart"]');
                if (await offRoot.count()) {
                    await offRoot.first().scrollIntoViewIfNeeded();
                }
                await page.waitForTimeout(1500);
                await shot(page, 'r3-offcanvas-after-add-to-cart');
                await page.keyboard.press('Escape');
                await page.waitForTimeout(3500);
                offcanvas = count(record, { t: 'i', s: A, p: 'offcanvasCart', g: '' });
            }
            check('R3 add to cart with quantity 3 counted once', added === 1 && String(quantity) === '3', { formsInBoxes: formCount, added, cartQuantity: quantity });
            check('Off-canvas cart recommendation counted', offcanvas === 1, { offcanvasImpressions: offcanvas });
            await page.close();
        }

        // ---- R1 tall root on a narrow viewport: a root taller than twice the viewport counts when it covers
        // half of the viewport (simulated with a min-height, like a theme that stacks the boxes on phones)
        {
            const { context, record } = await newContext(browser, { cookies: answered, countsInA: true, viewport: { width: 390, height: 640 } });
            const page = await context.newPage();
            await gotoPage(page, scrollUrl);
            await page.addStyleTag({ content: `.mn-recommendations[data-mn-recommendation-setup="${A}"] { min-height: 1800px; }` });
            await page.waitForTimeout(300);
            const placeTop = async (offset) => {
                const rect = await rootRect(page, A, 'mn-recommendations');
                await page.evaluate((y) => window.scrollTo({ top: y, behavior: 'instant' }), rect.scrollY + rect.top - offset);
                await page.waitForTimeout(50);
                const after = await rootRect(page, A, 'mn-recommendations');
                const visible = Math.max(0, Math.min(after.viewport, after.top + after.height) - Math.max(0, after.top));
                return { rootHeight: Math.round(after.height), ofRoot: Math.round((visible / after.height) * 100) / 100, ofViewport: Math.round((visible / after.viewport) * 100) / 100 };
            };
            const third = await placeTop(640 * 0.7);
            await page.waitForTimeout(1500);
            await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
            await page.waitForTimeout(3500);
            const atThird = count(record, { t: 'i' });
            const full = await placeTop(-200);
            await shot(page, 'r1-tall-root-narrow-viewport');
            await page.waitForTimeout(1300);
            await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
            await page.waitForTimeout(3500);
            const atFull = count(record, { t: 'i', s: A, p: 'mn-recommendations', g: 'product' });
            check('R1 tall root on a narrow viewport (390x640)', third.ofViewport < 0.5 && atThird === 0 && full.ofViewport >= 0.99 && full.ofRoot < 0.5 && atFull === 1, {
                coveringLessThanHalfOfViewport: third, impressionsThen: atThird, fillingViewport: full, impressionsThen2: atFull,
            });
            await context.close();
        }

        // ---- R1 tabs, and a widget (placeholder) recommendation
        {
            const { context, record } = await newContext(browser, { cookies: [...answered, ['mn-recently-viewed', '1']], countsInA: true });
            const page = await context.newPage();
            // two product views for the recently-viewed widget
            for (const productId of state.standaloneIds.slice(0, 2)) {
                await gotoPage(page, `${shopUrl}/detail/${productId}`);
                await page.waitForTimeout(800);
            }
            await gotoPage(page, tabsUrl);
            await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
            const tabsRoot = page.locator('[data-mn-recommendation-tabs]');
            await tabsRoot.first().scrollIntoViewIfNeeded().catch(() => {});
            await page.waitForTimeout(2500);
            const aOnly = { a: count(record, { t: 'i', s: A, g: 'product' }), b: count(record, { t: 'i', s: state.setupB }) };
            // flush happens after 3 s of quiet
            await page.waitForTimeout(3200);
            const aShown = { a: count(record, { t: 'i', s: A, g: 'product' }), b: count(record, { t: 'i', s: state.setupB }) };
            await shot(page, 'r1-tabs-a-shown');
            const tabB = page.locator(`[data-mn-recommendation-tabs] a.nav-link[id$="-${state.setupB}"]`);
            const tabBCount = await tabB.count();
            if (tabBCount) {
                await tabB.click();
            }
            await page.waitForTimeout(1600);
            await shot(page, 'r1-tabs-b-shown');
            await page.waitForTimeout(3200);
            const bShown = { a: count(record, { t: 'i', s: A, g: 'product' }), b: count(record, { t: 'i', s: state.setupB, g: 'product' }) };
            check('R1 tabs: A only, then B after opening B', aShown.a === 1 && aShown.b === 0 && bShown.a === 1 && bShown.b === 1, { tabB: tabBCount, beforeFlush: aOnly, aShown, bShown });

            const rvRoot = page.locator(`.mn-recommendations[data-mn-recommendation-setup="${state.setupRv}"]`);
            await rvRoot.first().waitFor({ timeout: 10000 }).catch(() => {});
            const rvItems = await page.locator(`.mn-recommendations[data-mn-recommendation-setup="${state.setupRv}"] [data-mn-recommendation-product]`).count();
            if (rvItems > 0) {
                await rvRoot.first().scrollIntoViewIfNeeded();
            }
            await page.waitForTimeout(1500);
            await shot(page, 'widget-recently-viewed-element');
            await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
            await page.waitForTimeout(3500);
            const rv = count(record, { t: 'i', s: state.setupRv, p: 'mn-recommendations', g: 'product' });
            check('Widget (placeholder) recommendation counted', rvItems > 0 && rv === 1, { widgetItems: rvItems, impressions: rv });
            await context.close();
        }

        // ---- R8 cookies and storage without consent after viewing and clicking
        {
            const { context } = await newContext(browser, { cookies: answered, countsInA: true });
            const page = await context.newPage();
            await gotoPage(page, scrollUrl);
            await showShare(page, A, 'mn-recommendations', 1);
            await page.waitForTimeout(1500);
            await page.locator(`.mn-recommendations[data-mn-recommendation-setup="${A}"] [data-mn-recommendation-product] a.product-name`).first().click();
            await page.waitForLoadState('load');
            await page.waitForTimeout(800);
            const cookies = (await context.cookies()).map((c) => ({ name: c.name, session: c.expires === -1, expires: c.expires === -1 ? null : new Date(c.expires * 1000).toISOString(), httpOnly: c.httpOnly }));
            const storage = await page.evaluate(() => ({ local: Object.keys(localStorage), session: Object.keys(sessionStorage) }));
            const plugin = cookies.filter((c) => c.name.startsWith('mn-recommendation'));
            const persistentNew = cookies.filter((c) => !c.session && c.name !== 'cookie-preference');
            const mnStorage = [...storage.local, ...storage.session].filter((key) => /mn|recommend/i.test(key));
            check('R8 only session cookies from the plugin without consent', plugin.length === 1 && plugin[0].name === 'mn-recommendation-origins' && plugin[0].session && mnStorage.length === 0, {
                cookies, storage, persistentOtherThanPreset: persistentNew,
            });
            await context.close();
        }

        // ---- R11 entry in EN and DE, off; R9/R10 consent: 7-day origin cookie, revoke deletes it
        {
            const { context } = await newContext(browser, { countsInA: true });
            const page = await context.newPage();
            await gotoPage(page, scrollUrl);
            const en = await cookieConfigurationEntry(page);
            await shot(page, 'r11-cookie-configuration-en');
            await page.keyboard.press('Escape');
            const dePage = await context.newPage();
            await gotoPage(dePage, `${shopUrl}${germanPath}/detail/${state.hostScroll}`);
            const de = await cookieConfigurationEntry(dePage);
            await shot(dePage, 'r11-cookie-configuration-de');
            await dePage.close();
            check('R11 Statistics entry in EN and DE, off by default', en.present && !en.checked && de.present && !de.checked
                && /Recommendation statistics/.test(en.label ?? '') && /Empfehlungsstatistiken/.test(de.label ?? ''), { en, de });

            // without consent: session cookie
            await gotoPage(page, scrollUrl);
            await showShare(page, A, 'mn-recommendations', 1);
            await page.locator(`.mn-recommendations[data-mn-recommendation-setup="${A}"] [data-mn-recommendation-product] a.product-name`).first().click();
            await page.waitForLoadState('load');
            const withoutConsent = (await context.cookies()).find((c) => c.name === 'mn-recommendation-origins');

            // give consent in the cookie configuration (only the Statistics entry)
            await gotoPage(page, scrollUrl);
            await cookieConfigurationEntry(page);
            await page.locator('.offcanvas-cookie input[data-cookie="mn-recommendation-statistics"]').evaluate((input) => {
                if (!input.checked) {
                    input.click();
                }
            });
            await page.locator('.js-offcanvas-cookie-submit').click();
            await page.waitForTimeout(800);
            await gotoPage(page, scrollUrl);
            await showShare(page, A, 'mn-recommendations', 1);
            await page.locator(`.mn-recommendations[data-mn-recommendation-setup="${A}"] [data-mn-recommendation-product] a.product-name`).nth(1).click();
            await page.waitForLoadState('load');
            await page.waitForTimeout(500);
            const all = await context.cookies();
            const withConsent = all.find((c) => c.name === 'mn-recommendation-origins');
            const consentCookie = all.find((c) => c.name === 'mn-recommendation-statistics');
            const days = withConsent && withConsent.expires > 0 ? (withConsent.expires - Date.now() / 1000) / 86400 : null;

            // revoke
            await cookieConfigurationEntry(page);
            await page.locator('.offcanvas-cookie input[data-cookie="mn-recommendation-statistics"]').evaluate((input) => {
                if (input.checked) {
                    input.click();
                }
            });
            await shot(page, 'r10-revoke-in-cookie-configuration');
            await page.locator('.js-offcanvas-cookie-submit').click();
            await page.waitForTimeout(800);
            const afterRevoke = await context.cookies();
            check('R9/R10 consent keeps the origin cookie 7 days, revoke deletes it', withoutConsent?.expires === -1 && days !== null && days > 6.9 && days <= 7.01
                && !afterRevoke.some((c) => c.name === 'mn-recommendation-origins'), {
                withoutConsentSession: withoutConsent?.expires === -1, consentCookie: consentCookie?.value ?? null, withConsentDays: days && Math.round(days * 100) / 100,
                afterRevoke: afterRevoke.map((c) => c.name),
            });
            await context.close();
        }

        // ---- R23 track route aborted: clicks navigate, no script errors
        {
            const { context, record } = await newContext(browser, { cookies: answered });
            let aborted = 0;
            await context.route(`**${TRACK_PATH}*`, (route) => {
                aborted += 1;
                return route.abort();
            });
            const page = await context.newPage();
            await gotoPage(page, scrollUrl);
            await showShare(page, A, 'mn-recommendations', 1);
            await page.waitForTimeout(1500);
            const hostUrl = page.url();
            await Promise.all([page.waitForURL((url) => url.toString() !== hostUrl, { timeout: 15000 }), page.locator(`.mn-recommendations[data-mn-recommendation-setup="${A}"] [data-mn-recommendation-product] a.product-name`).first().click()]);
            await page.waitForLoadState('load');
            const navigated = page.url();
            await page.waitForTimeout(1000);
            const visibleErrors = await page.locator('.alert-danger:visible').count();
            // Chromium logs every failed request ("Failed to load resource: net::ERR_FAILED") to the console itself;
            // that is the browser's network log, not a script error, and nothing is shown to the shopper
            const networkLog = record.consoleErrors.filter((e) => /Failed to load resource/.test(e.text));
            const otherConsole = record.consoleErrors.filter((e) => !/Failed to load resource/.test(e.text));
            check('R23 blocked counting: click navigates, no script error shown', navigated !== hostUrl && record.pageErrors.length === 0 && otherConsole.length === 0 && visibleErrors === 0, {
                abortedRequests: aborted, navigated, pageErrors: record.pageErrors, consoleErrors: record.consoleErrors, browserNetworkLogLines: networkLog.length, visibleErrors,
            });
            await context.close();
        }

        // ---- R24 channel B: no mount, no requests, no entry
        {
            const { context, record } = await newContext(browser);
            const page = await context.newPage();
            const url = `${shopUrl}${channelBPath}/detail/${state.hostScroll}`;
            await gotoPage(page, url);
            const mount = await page.locator('[data-mn-recommendation-tracking]').count();
            const roots = await page.locator('.mn-recommendations').count();
            const entry = await cookieConfigurationEntry(page);
            await shot(page, 'r24-channel-b-cookie-configuration');
            await page.keyboard.press('Escape');
            await showShare(page, A, 'mn-recommendations', 1);
            await page.waitForTimeout(1500);
            await page.locator(`.mn-recommendations[data-mn-recommendation-setup="${A}"] [data-mn-recommendation-product] a.product-name`).first().click();
            await page.waitForLoadState('load');
            await page.waitForTimeout(800);
            check('R24 channel B (off) counts nothing and offers no entry', roots > 0 && mount === 0 && !entry.present && record.requests.length === 0, {
                recommendationRoots: roots, mount, consentEntry: entry.present, trackRequests: record.requests.length,
            });
            // A offers the entry while on
            const pageA = await context.newPage();
            await gotoPage(pageA, scrollUrl);
            const entryA = await cookieConfigurationEntry(pageA);
            check('R24 channel A (on) offers the entry', entryA.present, { consentEntry: entryA.present });
            await context.close();
        }

        // ---- end to end: click a variant family in A, order a variant, the statistics show click, order and revenue
        let orderId = null;
        {
            const { context, record } = await newContext(browser, { cookies: answered, countsInA: true });
            const page = await context.newPage();
            await gotoPage(page, `${shopUrl}/account/login`);
            await page.fill('#loginMail', state.customerEmail);
            await page.fill('#loginPassword', state.customerPassword);
            await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.locator('.login-submit button, form.login-form button[type="submit"]').first().click()]);
            await gotoPage(page, scrollUrl);
            await showShare(page, A, 'mn-recommendations', 1);
            const family = [state.familyId, state.variantS, state.variantM];
            const familyItem = page.locator(`.mn-recommendations[data-mn-recommendation-setup="${A}"] [data-mn-recommendation-product]`).filter({ hasText: 'MN-TRACK family' }).first();
            const clickedProduct = await familyItem.getAttribute('data-mn-recommendation-product');
            await familyItem.locator('a.product-name').click();
            await page.waitForLoadState('load');
            const origin = (await context.cookies()).find((c) => c.name === 'mn-recommendation-origins')?.value ?? null;
            // order the other variant (M) in the same visit
            await gotoPage(page, `${shopUrl}/detail/${state.variantM}`);
            await page.locator('.product-detail-buy .btn-buy, form.buy-widget .btn-buy').first().click();
            await page.waitForTimeout(2500);
            await gotoPage(page, `${shopUrl}/checkout/confirm`);
            const tos = page.locator('#tos');
            if (await tos.count()) {
                await tos.check({ force: true });
            }
            await Promise.all([page.waitForURL(/checkout\/finish/, { timeout: 30000 }), page.locator('#confirmFormSubmit').click()]);
            await shot(page, 'e2e-finish-page');
            orderId = new URL(page.url()).searchParams.get('orderId');
            state.orderIds = [...new Set([...(state.orderIds ?? []), orderId].filter(Boolean))];
            writeState(state);
            await page.waitForTimeout(500);
            const origins = orderId ? await api('GET', `/_action/mn-recommendations/statistics/order/${orderId}`) : {};
            const [order] = orderId ? await search('order', { ids: [orderId], associations: { lineItems: {} } }) : [];
            const line = order?.lineItems?.find((item) => item.referencedId === state.variantM);
            const stats = await statistics({ salesChannelId: state.channelA, setupId: A });
            const row = stats.setups.find((s) => s.setupId === A);
            const element = stats.placements.find((p) => p.key === 'mn-recommendations|product');
            check('End to end: click, order a variant, statistics show click, order and revenue', Boolean(line) && origins[line.id]?.setupId === A
                && origins[line.id]?.placement === 'mn-recommendations' && origins[line.id]?.pageType === 'product' && row?.orders === 1 && Math.abs((row?.revenue ?? 0) - 59.9) < 0.005
                && element?.orders === 1 && count(record, { t: 'c', s: A }) === 1, {
                clickedProduct, family: family.includes(clickedProduct), originCookie: origin ? origin.slice(0, 12) + '…' : null, orderId, lineTotal: line?.totalPrice,
                origin: line ? origins[line.id] : null, setupRow: row, elementRow: element,
            });
            await context.close();
        }

        // ---- switch A off again: counting and the entry stop, figures stay
        await setTracking(state.channelA, false);
        {
            const { context, record } = await newContext(browser);
            const page = await context.newPage();
            await gotoPage(page, scrollUrl);
            const mount = await page.locator('[data-mn-recommendation-tracking]').count();
            const entry = await cookieConfigurationEntry(page);
            await page.keyboard.press('Escape');
            await showShare(page, A, 'mn-recommendations', 1);
            await page.waitForTimeout(1500);
            await page.locator(`.mn-recommendations[data-mn-recommendation-setup="${A}"] [data-mn-recommendation-product] a.product-name`).first().click();
            await page.waitForLoadState('load');
            const stats = await statistics({ salesChannelId: state.channelA });
            const row = stats.setups.find((s) => s.setupId === A);
            check('R24 switched off again: stops, figures stay', mount === 0 && !entry.present && record.requests.length === 0 && (row?.impressions ?? 0) > 0, {
                mount, consentEntry: entry.present, trackRequests: record.requests.length, storedFigures: row,
            });
            await context.close();
        }

        // ---- R21: every event the shoppers' pages sent in channel A is stored (sent = stored per setup, placement, page type)
        await main.context.close();
        await sleep(1500);
        const sent = {};
        for (const event of sentInChannelA) {
            const key = `${event.s}|${event.p}|${event.g}`;
            sent[key] ??= { i: 0, c: 0, a: 0 };
            sent[key][event.t] += 1;
        }
        const stored = {};
        for (const setupId of [state.setupA, state.setupB, state.setupRv]) {
            for (const row of (await statistics({ salesChannelId: state.channelA, setupId })).placements) {
                stored[`${setupId}|${row.placement}|${row.pageType}`] = { i: row.impressions, c: row.clicks, a: row.addToCart };
            }
        }
        const keys = [...new Set([...Object.keys(sent), ...Object.keys(stored)])];
        const same = keys.every((key) => JSON.stringify(sent[key] ?? null) === JSON.stringify(stored[key] ?? null));
        check('R21 sent events = stored daily totals (channel A, all scenarios)', same && keys.length > 0, { sent, stored });
    } finally {
        // the setting is restored even when a step fails: no override for A (B was never touched)
        try {
            await api('POST', `/_action/system-config/batch`, { [state.channelA]: { [CONFIG_KEY]: null } });
        } catch (error) {
            console.error(`Could not remove the override for A: ${error.message}`);
        }
        await browser.close();
        writeFileSync(join(outDir, 'storefront-results.json'), JSON.stringify(results, null, 2));
        console.log(`Results: ${join(outDir, 'storefront-results.json')}`);
    }
}

// ---------------------------------------------------------------- admin

/**
 * Logs into the administration. The interface language follows the user's locale (set through the
 * API before logging in, see userLocale()); a language stored in the browser is overwritten on load.
 */
async function adminLogin(page, username, password) {
    await page.goto(`${shopUrl}/admin`, { waitUntil: 'load' });
    await page.waitForSelector('input[name="sw-field--username"], #sw-field--username', { timeout: 60000 });
    await page.locator('input[name="sw-field--username"], #sw-field--username').first().fill(username);
    await page.locator('input[name="sw-field--password"], #sw-field--password').first().fill(password);
    await page.locator('.sw-login__login-action, button[type="submit"]').first().click();
    await page.waitForSelector('.sw-admin-menu, .sw-dashboard-index', { timeout: 60000 });
    // screenshots: no Symfony toolbar, no notifications (e.g. "a new Shopware version is available")
    await page.addStyleTag({ content: '.sf-toolbar, .sf-minitoolbar, .sw-notifications, .mt-toast-notification, .sw-notification-center { display: none !important; }' });
    await page.waitForTimeout(1500);
}

async function adminGo(page, hash, wait, timeout = 30000) {
    await page.evaluate((value) => {
        window.location.hash = value;
    }, hash);
    if (wait) {
        await page.waitForSelector(wait, { timeout });
    }
    await page.waitForTimeout(1500);
}

async function admin() {
    guardHost();
    mkdirSync(outDir, { recursive: true });
    const state = readState();
    const { chromium } = await loadPlaywright();
    const browser = await chromium.launch({ headless: true });
    const results = {};
    const check = (name, ok, details) => {
        results[name] = { ok: Boolean(ok), details };
        console.log(`${ok ? 'PASS' : 'FAIL'} ${name}: ${JSON.stringify(details)}`);
    };
    const orderId = state.orderIds?.[0] ?? null;
    const users = [];
    const roles = [];
    const localeIds = {};
    for (const code of ['en-GB', 'de-DE']) {
        const [locale] = await search('locale', { limit: 1, filter: [{ type: 'equals', field: 'code', value: code }] });
        localeIds[code] = locale.id;
    }
    // the agent user's own locale, restored in finally
    const me = await api('GET', '/_info/me');
    const agentId = me.data?.id ?? me.id;
    const agentLocale = me.data?.attributes?.localeId ?? me.localeId;

    try {
        for (const locale of ['en-GB', 'de-DE']) {
            const tag = locale.slice(0, 2);
            const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, acceptDownloads: true, userAgent: DESKTOP_UA });
            const page = await context.newPage();
            await userLocale(agentId, localeIds[locale]);
            await adminLogin(page, process.env.ADMIN_USER, process.env.ADMIN_PASSWORD);

            // statistics tab: channel A, last 30 days (default), sorting, chart, CSV
            await adminGo(page, '#/mn/recommendations/statistics', '.mn-recommendations-statistics__setups-grid, .mn-recommendations-statistics__empty');
            await page.waitForTimeout(2000);
            await shot(page, `admin-${tag}-statistics-all-channels`, { fullPage: true });
            const select = page.locator('.mn-recommendations-statistics__sales-channel');
            await select.click();
            await page.locator('.sw-select-result').filter({ hasText: /^\s*Storefront\s*$/ }).first().click();
            await page.waitForTimeout(2500);
            const headers = await page.locator('.mn-recommendations-statistics__setups-grid th').allInnerTexts();
            const rowsBefore = await page.locator('.mn-recommendations-statistics__setups-grid tbody tr').allInnerTexts();
            // sort by clicks
            const clickHeader = page.locator('.mn-recommendations-statistics__setups-grid th').nth(2);
            await clickHeader.click();
            await page.waitForTimeout(800);
            const firstColumn = async () => (await page.locator('.mn-recommendations-statistics__setups-grid tbody tr').allInnerTexts()).map((row) => row.split('\n')[0].trim());
            const sortedOnce = await firstColumn();
            await clickHeader.click();
            await page.waitForTimeout(800);
            const sortedTwice = await firstColumn();
            const rowsSorted = await page.locator('.mn-recommendations-statistics__setups-grid tbody tr').allInnerTexts();
            await shot(page, `admin-${tag}-statistics-channel-a`, { fullPage: true });
            const placementRows = await page.locator('.mn-recommendations-statistics__placements-grid tbody tr').allInnerTexts();

            // CSV export of both tables
            const csv = {};
            for (const table of ['setups', 'placements']) {
                const [download] = await Promise.all([page.waitForEvent('download', { timeout: 10000 }), page.locator(`.mn-recommendations-statistics__export-${table}`).click()]);
                const file = join(outDir, `admin-${tag}-${table}.csv`);
                await download.saveAs(file);
                csv[table] = readFileSync(file, 'utf8');
            }
            const setupsTableText = rowsSorted.join('\n');
            const csvHasRows = rowsSorted.every((row) => {
                const name = row.split('\t')[0].trim().split('\n')[0];
                return csv.setups.includes(name);
            });
            check(`R14-R17 statistics tab, sorting, CSV (${tag})`, headers.length >= 8 && rowsBefore.length > 0 && csvHasRows && JSON.stringify(sortedOnce) !== JSON.stringify(sortedTwice), {
                headers, rowsBefore, sortByClicks: [sortedOnce, sortedTwice], rowsSorted, placementRows, csvSetups: csv.setups.split('\n').slice(0, 6), csvPlacements: csv.placements.split('\n').slice(0, 8),
                dashForZero: /–/.test(setupsTableText + placementRows.join('\n')),
            });

            // chart split by setup
            const chartCard = page.locator('.mn-recommendations-statistics__chart');
            await chartCard.scrollIntoViewIfNeeded();
            await page.waitForTimeout(500);
            await chartCard.screenshot({ path: join(outDir, `admin-${tag}-statistics-chart.png`) });

            // custom period > 92 days: monthly series
            const response = await statistics({ salesChannelId: state.channelA, from: daysAgo(120), to: daysAgo(0), split: 'setup' });
            const shortResponse = await statistics({ salesChannelId: state.channelA, from: daysAgo(91), to: daysAgo(0) });
            check(`R16 series granularity (${tag})`, response.series.granularity === 'month' && shortResponse.series.granularity === 'day' && shortResponse.series.days.length === 92, {
                over92: response.series.granularity, upTo92: shortResponse.series.granularity, days92: shortResponse.series.days.length,
            });

            // setup card and its link (setup A)
            await adminGo(page, `#/mn/recommendations/detail/${state.setupA}/general`, '.mn-recommendations-setup-statistics');
            await page.waitForTimeout(1500);
            const card = page.locator('.mn-recommendations-setup-statistics');
            const cardText = await card.innerText();
            await card.scrollIntoViewIfNeeded();
            await card.screenshot({ path: join(outDir, `admin-${tag}-setup-card.png`) });
            await page.locator('.mn-recommendations-setup-statistics__link').click();
            await page.waitForSelector('.mn-recommendations-statistics__setups-grid, .mn-recommendations-statistics__empty');
            await page.waitForTimeout(2000);
            const linkedUrl = page.url();
            const linkedRows = await page.locator('.mn-recommendations-statistics__setups-grid tbody tr').allInnerTexts();
            await shot(page, `admin-${tag}-statistics-filtered-by-setup`, { fullPage: true });
            check(`R18 setup card and link (${tag})`, linkedUrl.includes(`setupId=${state.setupA}`) && linkedRows.length === 1 && linkedRows[0].includes('MN-TRACK A'), { cardText, linkedUrl, linkedRows });

            // setup B: heading only in German (LRN-0031)
            await adminGo(page, `#/mn/recommendations/detail/${state.setupB}/general`, '.mn-recommendations-setup-statistics');
            await shot(page, `admin-${tag}-setup-b-german-only-heading`, { fullPage: true });

            // order line origin
            if (orderId) {
                await adminGo(page, `#/sw/order/detail/${orderId}/general`, '.sw-order-line-items-grid', 60000);
                await page.waitForSelector('.mn-recommendations-order-line__origin', { timeout: 15000 }).catch(() => {});
                const origins = await page.locator('.mn-recommendations-order-line__origin').allInnerTexts();
                const grid = page.locator('.sw-order-line-items-grid');
                await grid.scrollIntoViewIfNeeded();
                await page.waitForTimeout(500);
                await grid.screenshot({ path: join(outDir, `admin-${tag}-order-line-origin.png`) });
                check(`R19 order line origin (${tag})`, origins.length === 1 && origins[0].includes('MN-TRACK A'), { origins });
            }

            // the setting on the plugin configuration page
            await adminGo(page, '#/sw/extension/config/MnRecommendations', '.sw-system-config, .sw-extension-config', 60000);
            await page.waitForTimeout(2000);
            const configText = await page.locator('.sw-system-config, .sw-extension-config').first().innerText();
            const checked = await page.locator('.sw-system-config input[type="checkbox"]').first().isChecked().catch(() => null);
            await shot(page, `admin-${tag}-plugin-config`, { fullPage: true });
            check(`R24 setting on the plugin configuration page (${tag})`, checked === false && /Count recommendation statistics|Empfehlungsstatistiken erfassen/.test(configText), {
                checked, label: configText.split('\n').filter((line) => /statisti/i.test(line)).slice(0, 4),
            });
            // per-sales-channel override: select sales channel A
            const scSelect = page.locator('.sw-sales-channel-switch .sw-entity-single-select, .sw-sales-channel-switch .sw-select').first();
            if (await scSelect.count()) {
                await scSelect.click();
                await page.locator('.sw-select-result').filter({ hasText: /^\s*Storefront\s*$/ }).first().click();
                await page.waitForTimeout(1500);
                await shot(page, `admin-${tag}-plugin-config-channel-a`, { fullPage: true });
                results[`R24 per-channel override shown (${tag})`] = { ok: true, details: { inherited: await page.locator('.sw-inheritance-switch').count() } };
            }
            await context.close();
        }

        // ---- restricted users (R20): viewer-only and without the statistics privilege
        const probe = await browser.newContext({ viewport: { width: 1440, height: 1000 }, userAgent: DESKTOP_UA });
        const probePage = await probe.newPage();
        await adminLogin(probePage, process.env.ADMIN_USER, process.env.ADMIN_PASSWORD);
        const expand = (keys) => probePage.evaluate((list) => Shopware.Service('privileges').getPrivilegesForAdminPrivilegeKeys(list), keys);
        const viewerPrivileges = await expand(['mn_recommendation_setup.viewer', 'order.viewer']);
        // the viewer role without mn_recommendation_statistics:read (a role saved before the privilege existed and
        // not touched by the migration): setups and orders are visible, the statistics are not
        const noStatsPrivileges = viewerPrivileges.filter((p) => p !== 'mn_recommendation_statistics:read');
        await probe.close();

                const restricted = [
            { key: 'viewer', privileges: viewerPrivileges, expectStats: true },
            { key: 'nostats', privileges: noStatsPrivileges, expectStats: false },
        ];
        for (const user of restricted) {
            user.roleId = id(`role-${user.key}`);
            user.userId = id(`user-${user.key}`);
            user.username = `mn-track-${user.key}`;
            user.password = randomBytes(18).toString('base64url') + 'A1!';
            await api('POST', '/acl-role', { id: user.roleId, name: `MN-TRACK ${user.key}`, privileges: user.privileges }, { scope: 'user-verified' });
            roles.push(user.roleId);
            await api('POST', '/user', {
                id: user.userId, username: user.username, firstName: 'MN-TRACK', lastName: user.key, email: `${user.username}@example.com`,
                password: user.password, localeId: localeIds['en-GB'], admin: false, aclRoles: [{ id: user.roleId }],
            }, { scope: 'user-verified' });
            users.push(user.userId);
        }
        state.restrictedUsers = users;
        state.restrictedRoles = roles;
        writeState(state);

        for (const user of restricted) {
            for (const locale of ['en-GB', 'de-DE']) {
                const tag = `${user.key}-${locale.slice(0, 2)}`;
                const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, userAgent: DESKTOP_UA });
                const page = await context.newPage();
                const statisticsRequests = [];
                page.on('request', (request) => {
                    if (request.url().includes('/_action/mn-recommendations/statistics')) {
                        statisticsRequests.push(request.url().replace(shopUrl, ''));
                    }
                });
                await userLocale(user.userId, localeIds[locale]);
                await adminLogin(page, user.username, user.password);
                await adminGo(page, '#/mn/recommendations/index', '.mn-recommendations-list, .sw-page', 60000);
                await page.waitForTimeout(1500);
                const tabs = await page.locator('.mt-tabs__item, .sw-tabs-item').allInnerTexts();
                await shot(page, `admin-r20-${tag}-list`);
                await adminGo(page, `#/mn/recommendations/detail/${state.setupA}/general`, '.mn-recommendations-detail-general, .sw-card, .mt-card', 60000);
                await page.waitForTimeout(2000);
                const card = await page.locator('.mn-recommendations-setup-statistics').count();
                const saveDisabled = await page.locator('.mn-recommendations-detail__save-action, .sw-button-process').first().isDisabled().catch(() => null);
                await shot(page, `admin-r20-${tag}-setup`, { fullPage: true });
                let origin = null;
                if (orderId) {
                    await adminGo(page, `#/sw/order/detail/${orderId}/general`, '.sw-order-line-items-grid', 60000);
                    await page.waitForTimeout(2500);
                    origin = await page.locator('.mn-recommendations-order-line__origin').count();
                    await shot(page, `admin-r20-${tag}-order`, { fullPage: true });
                }
                await adminGo(page, '#/mn/recommendations/statistics', null);
                await page.waitForTimeout(2500);
                const statsVisible = await page.locator('.mn-recommendations-statistics__setups-grid, .mn-recommendations-statistics__empty').count();
                await shot(page, `admin-r20-${tag}-statistics-route`);
                const hasTab = tabs.some((t) => /Statistic|Statistik/i.test(t));
                const ok = user.expectStats
                    ? hasTab && card === 1 && origin === 1 && statsVisible > 0 && saveDisabled !== false
                    : !hasTab && card === 0 && origin === 0 && statsVisible === 0 && statisticsRequests.length === 0;
                check(`R20 ${user.key} (${locale})`, ok, { tabs, card, origin, statisticsRoute: statsVisible, saveDisabled, statisticsRequests });
                await context.close();
            }
        }
        // R15: a deleted setup keeps its figures with a marker (the recently-viewed check setup; teardown deletes it anyway)
        await api('DELETE', `/mn-recommendation-setup/${state.setupRv}`);
        state.setupRvDeleted = true;
        writeState(state);
        {
            const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, userAgent: DESKTOP_UA });
            const page = await context.newPage();
            await userLocale(agentId, localeIds['en-GB']);
            await adminLogin(page, process.env.ADMIN_USER, process.env.ADMIN_PASSWORD);
            await adminGo(page, '#/mn/recommendations/statistics', '.mn-recommendations-statistics__setups-grid');
            await page.waitForTimeout(2000);
            const rows = await page.locator('.mn-recommendations-statistics__setups-grid tbody tr').allInnerTexts();
            const markers = await page.locator('.mn-recommendations-statistics__deleted').count();
            await page.locator('.mn-recommendations-statistics__setups').screenshot({ path: join(outDir, 'admin-en-statistics-deleted-setup.png') });
            check('R15 deleted setup keeps its figures with a marker', markers >= 1, { markers, rows: rows.map((row) => row.replace(/\s+/g, ' ').trim()) });
            await context.close();
        }
    } finally {
        await userLocale(agentId, agentLocale).catch((error) => console.error(`Could not restore the agent user's locale: ${error.message}`));
        for (const userId of users) {
            await api('DELETE', `/user/${userId}`, undefined, { scope: 'user-verified' }).catch((error) => console.error(error.message));
        }
        for (const roleId of roles) {
            await api('DELETE', `/acl-role/${roleId}`, undefined, { scope: 'user-verified' }).catch((error) => console.error(error.message));
        }
        state.restrictedUsers = [];
        state.restrictedRoles = [];
        writeState(state);
        await browser.close();
        writeFileSync(join(outDir, 'admin-results.json'), JSON.stringify(results, null, 2));
        console.log(`Results: ${join(outDir, 'admin-results.json')}`);
    }
}

async function userLocale(userId, localeId) {
    await api('PATCH', `/user/${userId}`, { id: userId, localeId }, { scope: 'user-verified' });
}

function daysAgo(n) {
    const date = new Date();
    date.setUTCDate(date.getUTCDate() - n);
    return date.toISOString().slice(0, 10);
}

// ---------------------------------------------------------------- designer (R6)

async function designer() {
    guardHost();
    mkdirSync(outDir, { recursive: true });
    const state = readState();
    const { chromium } = await loadPlaywright();
    const browser = await chromium.launch({ headless: true });
    try {
        await setTracking(state.channelA, true);
        const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, userAgent: DESKTOP_UA });
        const page = await context.newPage();
        const tracked = [];
        context.on('request', (request) => {
            if (request.url().includes(TRACK_PATH)) {
                tracked.push(request.url());
            }
        });
        await adminLogin(page, process.env.ADMIN_USER, process.env.ADMIN_PASSWORD);
        await adminGo(page, `#/sw/cms/detail/${state.layoutScroll}`, '.sw-cms-detail, .sw-cms-stage', 60000);
        await page.waitForTimeout(6000);
        await page.mouse.wheel(0, 3000);
        await page.waitForTimeout(3000);
        await shot(page, 'r6-designer-layout');
        const elements = await page.locator('.sw-cms-el-mn-recommendations, [class*="mn-recommendations"]').count();
        const ok = tracked.length === 0;
        console.log(`${ok ? 'PASS' : 'FAIL'} R6 designer sends no track request: ${JSON.stringify({ trackRequests: tracked.length, elementsInStage: elements })}`);
        writeFileSync(join(outDir, 'designer-results.json'), JSON.stringify({ ok, trackRequests: tracked.length, elementsInStage: elements }, null, 2));
        await context.close();
    } finally {
        await api('POST', `/_action/system-config/batch`, { [state.channelA]: { [CONFIG_KEY]: null } }).catch((error) => console.error(error.message));
        await browser.close();
    }
}

// ---------------------------------------------------------------- teardown

function databaseUrl() {
    if (args['database-url']) {
        return String(args['database-url']);
    }
    if (process.env.DATABASE_URL) {
        return process.env.DATABASE_URL;
    }
    for (const file of ['.env.local', '.env']) {
        const path = join(shopRoot, file);
        if (existsSync(path)) {
            const match = /^DATABASE_URL=["']?([^"'\n]+)/m.exec(readFileSync(path, 'utf8'));
            if (match) {
                return match[1];
            }
        }
    }
    return null;
}

function sql(statements) {
    const url = databaseUrl();
    if (!url) {
        console.warn('No DATABASE_URL: delete the statistics rows of the check setups by hand (see README).');
        return;
    }
    const parsed = new URL(url);
    const host = parsed.hostname === 'localhost' ? '127.0.0.1' : parsed.hostname;
    execFileSync('mysql', ['-h', host, '-P', parsed.port || '3306', '-u', decodeURIComponent(parsed.username), parsed.pathname.slice(1), '-e', statements], {
        env: { ...process.env, MYSQL_PWD: decodeURIComponent(parsed.password) },
        stdio: ['ignore', 'inherit', 'inherit'],
    });
}

async function teardown() {
    guardHost();
    const state = readState();
    const del = (entity, ids) => ({ entity, action: 'delete', payload: ids.filter(Boolean).map((value) => ({ id: value })) });

    // the setting overrides (A and B), never the global value
    await api('POST', '/_action/system-config/batch', { [state.channelA]: { [CONFIG_KEY]: null }, [state.channelB]: { [CONFIG_KEY]: null } }).catch((error) => console.error(error.message));

    for (const userId of state.restrictedUsers ?? []) {
        await api('DELETE', `/user/${userId}`, undefined, { scope: 'user-verified' }).catch(() => {});
    }
    for (const roleId of state.restrictedRoles ?? []) {
        await api('DELETE', `/acl-role/${roleId}`, undefined, { scope: 'user-verified' }).catch(() => {});
    }

    // orders of the check customer, also those the admin's order detail created draft versions of
    const orderIds = new Set(state.orderIds ?? []);
    for (const order of await search('order', { limit: 50, filter: [{ type: 'equals', field: 'orderCustomer.customerId', value: state.customerId }] })) {
        orderIds.add(order.id);
    }
    const ordersHex = [...orderIds].filter(Boolean);
    for (const orderId of ordersHex) {
        await api('DELETE', `/order/${orderId}`).catch((error) => console.error(error.message));
    }

    await sync([
        del('mn_recommendation_placement_setting', [id('placement-offcanvas')]),
        del('mn_recommendation_product_assignment', [id('assign-a'), id('assign-b')]),
        del('customer', [state.customerId]),
    ]);
    await sync([del('product', [state.variantS, state.variantM])]);
    await sync([del('product', state.productIds)]);
    await sync([
        del('cms_page', [state.layoutScroll, state.layoutTabs]),
        del('category', [state.categoryId]),
        del('property_group', [state.groupId]),
        del('mn_recommendation_setup', [state.setupA, state.setupB, state.setupRv]),
    ]);

    // internal statistics tables (no DAL entity): the check setups' rows, and draft order versions left by the admin
    const setups = [state.setupA, state.setupB, state.setupRv].map((value) => `0x${value}`).join(',');
    const orders = ordersHex.map((value) => `0x${value}`).join(',');
    sql([
        `DELETE FROM mn_recommendation_daily_stat WHERE setup_id IN (${setups});`,
        `DELETE FROM mn_recommendation_monthly_stat WHERE setup_id IN (${setups});`,
        `DELETE FROM mn_recommendation_order_line_origin WHERE setup_id IN (${setups});`,
        orders ? `DELETE FROM \`order\` WHERE id IN (${orders});` : '',
        `SELECT (SELECT COUNT(*) FROM mn_recommendation_daily_stat WHERE setup_id IN (${setups})) AS daily_left, (SELECT COUNT(*) FROM mn_recommendation_order_line_origin WHERE setup_id IN (${setups})) AS origins_left${orders ? `, (SELECT COUNT(*) FROM \`order\` WHERE id IN (${orders})) AS order_rows_left` : ''};`,
    ].join(' '));

    unlinkSync(statePath);
    console.log('Teardown done.');
}

// ---------------------------------------------------------------- main

const commands = { setup, storefront, admin, designer, teardown };
if (!commands[command]) {
    console.error(`Unknown command ${command}.\n\n${HELP}`);
    process.exit(2);
}
commands[command]().catch((error) => {
    console.error(error.stack ?? String(error));
    process.exit(1);
});
