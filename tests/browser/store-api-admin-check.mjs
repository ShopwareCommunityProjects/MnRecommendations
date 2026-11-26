#!/usr/bin/env node
/*
 * Administration check of FEAT-0008 R15 (T9): placements, box settings and the counting switch
 * can be set for a headless (Store API) sales channel as for a storefront, in English and German,
 * and a viewer-only user sees them read only. The settings made in the administration are then
 * read back through the Store API (R2, R11 follow them). Usage: tests/browser/README.md.
 *
 * Only for a test shop: it writes through the Admin API and refuses any host other than
 * localhost, 127.0.0.1 or ::1 (also for DATABASE_URL). It creates its own data and removes it again (also on failure).
 */

import { createHash, randomBytes } from 'node:crypto';
import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync, writeFileSync, mkdirSync, unlinkSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const HELP = `Usage: node tests/browser/store-api-admin-check.mjs <command> [options]

Commands:
  run        setup, admin and Store API checks, then teardown (teardown also runs after a failure)
  teardown   delete everything the check creates (fixed ids) and restore rows kept aside, e.g. after an aborted run;
             pass the same --out as the aborted run (the rows kept aside are in <out>/kept-placement-rows.json)
  --help     this text

Options:
  --shop-url=URL    shop base URL as reachable from where the script runs (default http://localhost)
  --out=DIR         screenshots and results (default <tmp>/mn-store-api-admin-check)
  --shop-root=DIR   shop root for DATABASE_URL (default /var/www/html)

Environment: ADMIN_USER, ADMIN_PASSWORD (an administration user with full rights; pass them with
docker exec --env-file, never on a command line).`;

const args = parseArgs(process.argv.slice(2));
const command = args._[0];
if (!command || args.help || command === '--help') {
    console.log(HELP);
    process.exit(0);
}

const shopUrl = String(args['shop-url'] ?? 'http://localhost').replace(/\/$/, '');
const outDir = resolve(String(args.out ?? join(tmpdir(), 'mn-store-api-admin-check')));
const shopRoot = String(args['shop-root'] ?? '/var/www/html');

const id = (key) => createHash('md5').update('mn-store-api-admin-check:' + key).digest('hex');
const CONFIG_KEY = 'MnRecommendations.config.trackingEnabled';
const SALES_CHANNEL_TYPE_API = 'f183ee5650cf4bdb8a774337575067a6';
const CURRENCY_EUR = 'b7d2554b0ce847cd82f3ac9bd1c0dfca';
const DESKTOP_UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
const VIEWPORT = { width: 1440, height: 1000 };

const CHANNEL_NAME = 'MN-API-CHECK headless';
const SETUP_NAME = 'MN-API-CHECK setup';
const HEADING_EN = 'MN-API-CHECK goes well with';
const HEADING_DE = 'MN-API-CHECK passt dazu';
// rows of other channels kept aside during the check (see keepInvalidRowsAside); restored by run and teardown
const keptRowsPath = join(outDir, 'kept-placement-rows.json');
const ids = {
    channel: id('channel'),
    setup: id('setup'),
    manufacturer: id('manufacturer'),
    products: [id('product-1'), id('product-2'), id('product-3')],
    viewerRole: id('role-viewer'),
    viewerUser: id('user-viewer'),
};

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

const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

function guardLocal(host, what) {
    if (!LOCAL_HOSTS.includes(host)) {
        throw new Error(`Refusing to write to ${what} ${host}: only localhost, 127.0.0.1 and ::1 are allowed.`);
    }
}

function guardHost() {
    guardLocal(new URL(shopUrl).hostname, 'the shop at');
    console.log(`Target shop: ${shopUrl}`);
}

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

async function api(method, path, body, { scope = 'write' } = {}) {
    const response = await fetch(`${shopUrl}/api${path}`, {
        method,
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${await login(scope)}` },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    const text = await response.text();
    if (!response.ok) {
        throw new Error(`${method} ${path}: ${response.status} ${text.slice(0, 1500)}`);
    }
    return text ? JSON.parse(text) : null;
}

const search = async (entity, criteria) => (await api('POST', `/search/${entity}`, criteria)).data;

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

async function readTracking(salesChannelId) {
    const query = salesChannelId ? `?domain=MnRecommendations.config&salesChannelId=${salesChannelId}` : '?domain=MnRecommendations.config';
    const values = await api('GET', `/_action/system-config${query}`);
    return values?.[CONFIG_KEY] ?? null;
}

async function userLocale(userId, localeId) {
    await api('PATCH', `/user/${userId}`, { id: userId, localeId }, { scope: 'user-verified' });
}

// ---------------------------------------------------------------- Store API

async function storeApi(accessKey, method, path, { token = null, body, languageId = null } = {}) {
    const headers = { Accept: 'application/json', 'sw-access-key': accessKey, 'User-Agent': DESKTOP_UA };
    if (token) {
        headers['sw-context-token'] = token;
    }
    if (languageId) {
        headers['sw-language-id'] = languageId;
    }
    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
    }
    const response = await fetch(`${shopUrl}/store-api${path}`, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
    const text = await response.text();
    return { status: response.status, token: response.headers.get('sw-context-token'), json: text ? JSON.parse(text) : null };
}

// ---------------------------------------------------------------- database (rows without a DAL entity)

function databaseUrl() {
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
        console.warn(`No DATABASE_URL: delete the statistics rows of setup ${ids.setup} and the carts of channel ${ids.channel} by hand.`);
        return;
    }
    const parsed = new URL(url);
    guardLocal(parsed.hostname, 'the database at');
    const host = parsed.hostname === 'localhost' ? '127.0.0.1' : parsed.hostname;
    execFileSync('mysql', ['-h', host, '-P', parsed.port || '3306', '-u', decodeURIComponent(parsed.username), parsed.pathname.slice(1), '-e', statements], {
        env: { ...process.env, MYSQL_PWD: decodeURIComponent(parsed.password) },
        stdio: ['ignore', 'inherit', 'inherit'],
    });
}

// ---------------------------------------------------------------- setup

async function setup() {
    const [domain] = await search('sales-channel-domain', { limit: 1, filter: [{ type: 'equals', field: 'url', value: shopUrl }] });
    if (!domain) {
        throw new Error(`No storefront domain ${shopUrl} to copy the defaults from.`);
    }
    const [base] = await search('sales-channel', { ids: [domain.salesChannelId] });
    const [german] = await search('language', { limit: 1, filter: [{ type: 'equals', field: 'locale.code', value: 'de-DE' }] });
    const [english] = await search('language', { limit: 1, filter: [{ type: 'equals', field: 'locale.code', value: 'en-GB' }] });
    const [tax] = await search('tax', { limit: 1, sort: [{ field: 'position', order: 'ASC' }] });
    const accessKey = (await api('GET', '/_action/access-key/sales-channel')).accessKey;
    const languages = [...new Set([base.languageId, english?.id, german?.id].filter(Boolean))].map((value) => ({ id: value }));

    console.log('Creating the headless channel, products and setup ...');
    await sync([{
        entity: 'sales_channel',
        action: 'upsert',
        payload: [{
            id: ids.channel,
            typeId: SALES_CHANNEL_TYPE_API,
            name: CHANNEL_NAME,
            accessKey,
            active: true,
            languageId: base.languageId,
            currencyId: base.currencyId,
            paymentMethodId: base.paymentMethodId,
            shippingMethodId: base.shippingMethodId,
            countryId: base.countryId,
            customerGroupId: base.customerGroupId,
            navigationCategoryId: base.navigationCategoryId,
            languages,
            currencies: [{ id: base.currencyId }],
            paymentMethods: [{ id: base.paymentMethodId }],
            shippingMethods: [{ id: base.shippingMethodId }],
            countries: [{ id: base.countryId }],
        }],
    }]);
    const round = (n) => Math.round(n * 100) / 100;
    await sync([
        { entity: 'product_manufacturer', action: 'upsert', payload: [{ id: ids.manufacturer, name: 'MN-API-CHECK manufacturer' }] },
        {
            entity: 'product',
            action: 'upsert',
            payload: ids.products.map((productId, n) => ({
                id: productId,
                productNumber: `MN-API-CHECK-${n + 1}`,
                name: `MN-API-CHECK product ${n + 1}`,
                stock: 100,
                active: true,
                taxId: tax.id,
                manufacturerId: ids.manufacturer,
                price: [{ currencyId: CURRENCY_EUR, gross: 20 + n, net: round((20 + n) / (1 + tax.taxRate / 100)), linked: true }],
                visibilities: [{ id: id(`visibility-${n}`), salesChannelId: ids.channel, visibility: 30 }],
            })),
        },
        {
            entity: 'mn_recommendation_setup',
            action: 'upsert',
            payload: [{
                id: ids.setup,
                name: SETUP_NAME,
                type: 'ruleBased',
                config: { v: 1, rules: [{ type: 'sameManufacturer' }] },
                maxProducts: 8,
                active: true,
                translations: {
                    ...(english ? { [english.id]: { heading: HEADING_EN } } : {}),
                    ...(german ? { [german.id]: { heading: HEADING_DE } } : {}),
                },
            }],
        },
    ]);
    return { accessKey, germanLanguageId: german?.id ?? null, englishLanguageId: english?.id ?? null };
}

// ---------------------------------------------------------------- rows that would block the placements tab's Save

/**
 * The placements tab saves all cells at once and refuses to save while any cell is active without a setup
 * (e.g. a row whose setup was deleted: the setup id is set to null, the row stays active). Such rows of
 * other sales channels are kept aside for the check and restored exactly afterwards, as the integration
 * suites keep placement rows aside (CrossCuttingTestCase). The file lets "teardown" restore them after an
 * aborted run.
 */
async function keepInvalidRowsAside() {
    const rows = (await search('mn-recommendation-placement-setting', { limit: 500 }))
        .filter((row) => row.active && !row.setupId && row.salesChannelId !== ids.channel)
        .map((row) => ({ id: row.id, placement: row.placement, salesChannelId: row.salesChannelId, setupId: null, active: true, boxSettings: row.boxSettings ?? null }));
    if (rows.length === 0) {
        return [];
    }
    const kept = existsSync(keptRowsPath) ? JSON.parse(readFileSync(keptRowsPath, 'utf8')) : [];
    writeFileSync(keptRowsPath, JSON.stringify([...kept, ...rows], null, 2));
    await sync([{ entity: 'mn_recommendation_placement_setting', action: 'delete', payload: rows.map((row) => ({ id: row.id })) }]);
    console.log(`INFO kept aside ${rows.length} active placement row(s) without a setup in other sales channels (they block the tab's Save): ${JSON.stringify(rows)}`);
    return rows;
}

/** Every placement row outside the check's channel, in a stable order, with the columns a restore must keep. */
async function otherPlacementRows() {
    const rows = await search('mn-recommendation-placement-setting', { limit: 500, sort: [{ field: 'id', order: 'ASC' }] });
    return rows
        .filter((row) => row.salesChannelId !== ids.channel)
        .map((row) => ({ id: row.id, placement: row.placement, salesChannelId: row.salesChannelId, setupId: row.setupId ?? null, active: Boolean(row.active), boxSettings: row.boxSettings ?? null }));
}

async function restoreKeptRows({ warnIfMissing = false } = {}) {
    if (!existsSync(keptRowsPath)) {
        if (warnIfMissing) {
            console.warn(`No ${keptRowsPath}: nothing to restore. If the aborted run kept rows aside, run teardown with the same --out as that run.`);
        }
        return;
    }
    const rows = JSON.parse(readFileSync(keptRowsPath, 'utf8'));
    if (rows.length > 0) {
        await sync([{ entity: 'mn_recommendation_placement_setting', action: 'upsert', payload: rows }]);
        console.log(`Restored ${rows.length} placement row(s) kept aside.`);
    }
    unlinkSync(keptRowsPath);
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

function shot(page, name, options = {}) {
    return page.screenshot({ path: join(outDir, `${name}.png`), ...options });
}

async function adminLogin(page, username, password) {
    await page.goto(`${shopUrl}/admin`, { waitUntil: 'load' });
    await page.waitForSelector('input[name="sw-field--username"], #sw-field--username', { timeout: 60000 });
    await page.locator('input[name="sw-field--username"], #sw-field--username').first().fill(username);
    await page.locator('input[name="sw-field--password"], #sw-field--password').first().fill(password);
    await page.locator('.sw-login__login-action, button[type="submit"]').first().click();
    await page.waitForSelector('.sw-admin-menu, .sw-dashboard-index', { timeout: 60000 });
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

const rowSelector = (placement) => `.mn-recommendations-placements__row[data-placement="${placement}"][data-sales-channel-id="${ids.channel}"]`;

/** What the placements tab shows for the headless channel: one row per placement card, with its controls. */
async function placementRows(page) {
    await page.waitForSelector('.mn-recommendations-placements__card', { timeout: 30000 });
    await page.waitForTimeout(1500);
    const cards = await page.locator('.mn-recommendations-placements__card').count();
    const rows = page.locator(`.mn-recommendations-placements__row[data-sales-channel-id="${ids.channel}"]`);
    const out = [];
    for (let n = 0; n < await rows.count(); n++) {
        const row = rows.nth(n);
        out.push({
            placement: await row.getAttribute('data-placement'),
            label: (await row.locator('.mn-recommendations-placements__setup label').first().innerText().catch(() => '')).trim(),
            setupSelect: await row.locator('.mn-recommendations-placements__setup').count(),
            setupDisabled: await row.locator('.mn-recommendations-placements__setup input').first().isDisabled().catch(() => null),
            activeSwitch: await row.locator('.mn-recommendations-placements__active').count(),
            activeDisabled: await row.locator('.mn-recommendations-placements__active input').first().isDisabled().catch(() => null),
            boxSettingsButton: await row.locator('.mn-recommendations-placements__box-settings-button').count(),
            summary: (await row.locator('.mn-recommendations-placements__box-settings-summary').innerText().catch(() => '')).trim(),
            // the chosen setup: the select's text without its label, or its input's value
            selected: [
                (await row.locator('.mn-recommendations-placements__setup').first().innerText().catch(() => '')).replace(CHANNEL_NAME, '').trim(),
                await row.locator('.mn-recommendations-placements__setup input').first().inputValue().catch(() => ''),
            ].filter(Boolean).join(' | '),
        });
    }
    return { cards, rows: out };
}

/** The first object in a JSON value that matches (the statistics response nests its tables). */
function findRow(value, match) {
    if (Array.isArray(value)) {
        for (const entry of value) {
            const found = findRow(entry, match);
            if (found) {
                return found;
            }
        }
    } else if (value && typeof value === 'object') {
        if (match(value)) {
            return value;
        }
        return findRow(Object.values(value), match);
    }
    return null;
}

// ---------------------------------------------------------------- the check

async function run() {
    guardHost();
    mkdirSync(outDir, { recursive: true });
    const results = {};
    const info = {};
    const check = (name, ok, details) => {
        results[name] = { ok: Boolean(ok), details };
        console.log(`${ok ? 'PASS' : 'FAIL'} ${name}: ${JSON.stringify(details)}`);
    };
    const localeIds = {};
    for (const code of ['en-GB', 'de-DE']) {
        const [locale] = await search('locale', { limit: 1, filter: [{ type: 'equals', field: 'code', value: code }] });
        localeIds[code] = locale.id;
    }
    const me = await api('GET', '/_info/me');
    const agentId = me.data?.id ?? me.id;
    // /api/_info/me answers {data: {id, localeId, ...}} (no JSON:API attributes)
    const agentLocale = me.data?.localeId ?? me.data?.attributes?.localeId;
    if (!agentId || !agentLocale) {
        throw new Error('Could not read the agent user\'s id and locale from /api/_info/me; refusing to change the locale.');
    }
    const globalTrackingBefore = await readTracking(null);

    const { chromium } = await loadPlaywright();
    const browser = await chromium.launch({ headless: true });
    let othersBefore = null;
    try {
        await teardown({ quiet: true });
        const { accessKey, germanLanguageId } = await setup();
        // every placement row outside the check's channel, taken before rows are kept aside, so the comparison after
        // the restore covers the restored rows too
        othersBefore = await otherPlacementRows();
        const keptAside = await keepInvalidRowsAside();
        info['other channels: invalid placement rows kept aside'] = { rows: keptAside };

        // Store API before any administration change: no placement row, counting not set for the channel
        const cart = await storeApi(accessKey, 'POST', '/checkout/cart/line-item', { body: { items: [{ type: 'product', referencedId: ids.products[0], quantity: 1 }] } });
        const token = cart.token;
        const before = await storeApi(accessKey, 'GET', '/mn-recommendations/placement/cart', { token });
        check('Store API before: cart placement empty, counting off', cart.status === 200 && before.status === 200 && before.json.products.length === 0 && before.json.setupId === null && before.json.countingEnabled === false, {
            cartStatus: cart.status, status: before.status, setupId: before.json?.setupId, products: before.json?.products?.length, boxSettings: before.json?.boxSettings, countingEnabled: before.json?.countingEnabled,
        });

        // ---- the agent user (full rights), English and German
        for (const locale of ['en-GB', 'de-DE']) {
            const tag = locale.slice(0, 2);
            const context = await browser.newContext({ viewport: VIEWPORT, userAgent: DESKTOP_UA });
            const page = await context.newPage();
            const pageErrors = [];
            page.on('pageerror', (error) => pageErrors.push(error.message));
            await userLocale(agentId, localeIds[locale]);
            await adminLogin(page, process.env.ADMIN_USER, process.env.ADMIN_PASSWORD);

            // placements tab: the headless channel has a row in every placement card
            await adminGo(page, '#/mn/recommendations/placements', '.mn-recommendations-placements');
            const listed = await placementRows(page);
            const cartRow = page.locator(rowSelector('cart'));
            await cartRow.scrollIntoViewIfNeeded();
            await shot(page, `admin-${tag}-placements-headless-row`);
            check(`R15 placements tab lists the headless channel (${tag})`, listed.cards > 0 && listed.rows.length === listed.cards
                && listed.rows.every((row) => row.label === CHANNEL_NAME && row.setupSelect === 1 && row.boxSettingsButton === 1 && row.setupDisabled === false), listed);

            if (tag === 'en') {
                // choose the setup, switch the placement on, set compact boxes without price, save
                await cartRow.locator('.mn-recommendations-placements__setup .mt-select__selection').first().click();
                await page.locator('.mt-select-result').filter({ hasText: SETUP_NAME }).first().click();
                // choosing a setup doesn't switch the cell on; click the switch's label like a user
                await page.waitForTimeout(1000);
                const activeInput = cartRow.locator('.mn-recommendations-placements__active input').first();
                if (!(await activeInput.isChecked())) {
                    await cartRow.locator('.mn-recommendations-placements__active label').first().click();
                    await page.waitForTimeout(300);
                }
                await cartRow.locator('.mn-recommendations-placements__box-settings-button').click();
                const modal = page.locator('.mt-modal');
                await modal.waitFor({ timeout: 10000 });
                await page.waitForTimeout(800);
                // switches and checkboxes are clicked on their labels, like a user
                const customise = modal.locator('.mn-recommendations-box-settings__customise input').first();
                if (!(await customise.isChecked())) {
                    await modal.locator('.mn-recommendations-box-settings__customise label').first().click();
                    await page.waitForTimeout(300);
                }
                await modal.locator('.mn-recommendations-box-settings__size .mt-select__selection').first().click();
                await page.locator('.mt-select-result').filter({ hasText: /compact|kompakt/i }).first().click();
                await page.waitForTimeout(300);
                await modal.locator('.mn-recommendations-box-settings__part--price label').first().click();
                await page.waitForTimeout(300);
                await shot(page, `admin-${tag}-box-settings-modal`);
                await modal.locator('.mn-recommendations-placements__box-settings-apply').click();
                await page.waitForTimeout(800);
                await page.locator('.mn-recommendations-list__save-placements').click();
                await page.waitForTimeout(3000);
                await cartRow.scrollIntoViewIfNeeded();
                await shot(page, `admin-${tag}-placements-saved`);
                const [setting] = await search('mn-recommendation-placement-setting', { limit: 1, filter: [
                    { type: 'equals', field: 'placement', value: 'cart' }, { type: 'equals', field: 'salesChannelId', value: ids.channel },
                ] });
                const parts = setting?.boxSettings?.parts ?? [];
                check('R15 placement, setup, active switch and box settings saved for the headless channel (en)', setting?.setupId === ids.setup && setting?.active === true
                    && setting?.boxSettings?.size === 'compact' && !parts.includes('price') && parts.includes('name'), { setting: setting ? { setupId: setting.setupId, active: setting.active, boxSettings: setting.boxSettings } : null, pageErrors });
            } else {
                const row = listed.rows.find((entry) => entry.placement === 'cart');
                check(`R15 saved cart setting shown for the headless channel (${tag})`, row?.selected.includes(SETUP_NAME) && row.summary !== '', { row, pageErrors });
            }

            // plugin configuration: the counting switch for the headless channel
            await adminGo(page, '#/sw/extension/config/MnRecommendations', '.sw-system-config, .sw-extension-config', 60000);
            await page.waitForTimeout(2000);
            await page.locator('.sw-sales-channel-switch .sw-entity-single-select, .sw-sales-channel-switch .sw-select').first().click();
            await page.locator('.sw-select-result').filter({ hasText: CHANNEL_NAME }).first().click();
            await page.waitForTimeout(2000);
            const field = page.locator('.sw-system-config--field-mn-recommendations-config-tracking-enabled').first();
            const checkbox = field.locator('input[type="checkbox"]').first();
            const fieldText = `${await checkbox.getAttribute('aria-label').catch(() => '')} | ${(await field.innerText().catch(() => '')).trim()}`;
            if (tag === 'en') {
                // the channel inherits "All sales channels" until the inheritance is unlinked
                const inherited = field.locator('.mt-inheritance-switch--is-inherited').first();
                if (await inherited.count()) {
                    await inherited.click();
                    await page.waitForTimeout(500);
                }
                if (!(await checkbox.isChecked())) {
                    await field.locator('label').first().click();
                    await page.waitForTimeout(300);
                }
                if (!(await checkbox.isChecked())) {
                    await checkbox.click();
                }
                await page.waitForTimeout(300);
                await shot(page, `admin-${tag}-plugin-config-headless`, { fullPage: true });
                await page.locator('.sw-extension-config__save-action').first().click();
                await page.waitForTimeout(2500);
                const value = await readTracking(ids.channel);
                const globalValue = await readTracking(null);
                check('R15 counting switched on for the headless channel only (en)', value === true && globalValue === globalTrackingBefore, { headless: value, global: globalValue, globalBefore: globalTrackingBefore, fieldText, pageErrors });
            } else {
                const checked = await checkbox.isChecked().catch(() => null);
                await shot(page, `admin-${tag}-plugin-config-headless`, { fullPage: true });
                check(`R15 counting switch shown on for the headless channel (${tag})`, checked === true && /Empfehlungsstatistiken erfassen/.test(fieldText), { checked, fieldText, pageErrors });
            }
            await context.close();
        }

        // ---- Store API after the administration changes (R2, R11 and R6 follow the settings)
        const after = await storeApi(accessKey, 'GET', '/mn-recommendations/placement/cart', { token });
        const afterDe = germanLanguageId ? await storeApi(accessKey, 'GET', '/mn-recommendations/placement/cart', { token, languageId: germanLanguageId }) : null;
        const productIds = (after.json?.products ?? []).map((product) => product.id);
        check('Store API after: the cart placement follows the settings made in the administration', after.status === 200 && after.json.setupId === ids.setup
            && productIds.includes(ids.products[1]) && productIds.includes(ids.products[2]) && !productIds.includes(ids.products[0])
            && after.json.boxSettings?.size === 'compact' && !after.json.boxSettings.parts.includes('price') && after.json.countingEnabled === true
            && after.json.heading === HEADING_EN && (afterDe === null || afterDe.json.heading === HEADING_DE), {
            status: after.status, setupId: after.json?.setupId, productIds, boxSettings: after.json?.boxSettings, countingEnabled: after.json?.countingEnabled,
            heading: after.json?.heading, headingDe: afterDe?.json?.heading,
        });

        const report = await storeApi(accessKey, 'POST', '/mn-recommendations/events', { token, body: { events: [
            { type: 'impression', setupId: ids.setup, placement: 'cart' },
            { type: 'click', setupId: ids.setup, placement: 'cart', productId: ids.products[1] },
        ] } });
        const today = new Date().toISOString().slice(0, 10);
        const statistics = await api('POST', '/_action/mn-recommendations/statistics', { salesChannelId: ids.channel, from: today, to: today });
        const setupRow = findRow(statistics, (row) => row.setupId === ids.setup && 'impressions' in row);
        check('Store API report counted in the statistics of the headless channel (R11 follows the switch)', report.status === 204 && setupRow !== null
            && setupRow.impressions === 1 && setupRow.clicks === 1, { reportStatus: report.status, setupRow, keys: Object.keys(statistics ?? {}) });

        // ---- viewer-only user (restricted role, LRN-0031): sees the headless row read only
        const probe = await browser.newContext({ viewport: VIEWPORT, userAgent: DESKTOP_UA });
        const probePage = await probe.newPage();
        await userLocale(agentId, localeIds['en-GB']);
        await adminLogin(probePage, process.env.ADMIN_USER, process.env.ADMIN_PASSWORD);
        const privileges = await probePage.evaluate((list) => Shopware.Service('privileges').getPrivilegesForAdminPrivilegeKeys(list), ['mn_recommendation_setup.viewer']);
        await probe.close();
        const password = randomBytes(18).toString('base64url') + 'A1!';
        const username = 'mn-api-check-viewer';
        await api('POST', '/acl-role', { id: ids.viewerRole, name: 'MN-API-CHECK viewer', privileges }, { scope: 'user-verified' });
        await api('POST', '/user', {
            id: ids.viewerUser, username, firstName: 'MN-API-CHECK', lastName: 'viewer', email: `${username}@example.com`,
            password, localeId: localeIds['en-GB'], admin: false, aclRoles: [{ id: ids.viewerRole }],
        }, { scope: 'user-verified' });
        for (const locale of ['en-GB', 'de-DE']) {
            const tag = `viewer-${locale.slice(0, 2)}`;
            const context = await browser.newContext({ viewport: VIEWPORT, userAgent: DESKTOP_UA });
            const page = await context.newPage();
            const pageErrors = [];
            page.on('pageerror', (error) => pageErrors.push(error.message));
            await userLocale(ids.viewerUser, localeIds[locale]);
            await adminLogin(page, username, password);
            await adminGo(page, '#/mn/recommendations/placements', '.mn-recommendations-placements', 60000);
            const listed = await placementRows(page);
            const saveDisabled = await page.locator('.mn-recommendations-list__save-placements').first().isDisabled().catch(() => null);
            const cartRow = page.locator(rowSelector('cart'));
            await cartRow.scrollIntoViewIfNeeded();
            await shot(page, `admin-${tag}-placements-headless-row`);
            await cartRow.locator('.mn-recommendations-placements__box-settings-button').click();
            const modal = page.locator('.mt-modal');
            await modal.waitFor({ timeout: 10000 });
            await page.waitForTimeout(500);
            const customiseDisabled = await modal.locator('.mn-recommendations-box-settings__customise input').first().isDisabled().catch(() => null);
            const applyButtons = await modal.locator('.mn-recommendations-placements__box-settings-apply').count();
            await shot(page, `admin-${tag}-box-settings-modal`);
            await modal.locator('.mn-recommendations-placements__box-settings-cancel').click();
            const row = listed.rows.find((entry) => entry.placement === 'cart');
            check(`R15 viewer-only user sees the headless channel read only (${locale})`, listed.rows.length === listed.cards && listed.cards > 0
                && listed.rows.every((entry) => entry.setupDisabled === true && (entry.activeSwitch === 0 || entry.activeDisabled === true))
                && row?.selected.includes(SETUP_NAME) && saveDisabled === true && customiseDisabled === true && applyButtons === 0, {
                rows: listed.rows, saveDisabled, customiseDisabled, applyButtons, pageErrors,
            });
            // the plugin configuration needs more than the viewer role (informational)
            await adminGo(page, '#/sw/extension/config/MnRecommendations', null);
            await page.waitForTimeout(3000);
            const configFields = await page.locator('.sw-system-config').count();
            await shot(page, `admin-${tag}-plugin-config`);
            info[`viewer plugin configuration (${locale})`] = { configShown: configFields > 0, url: page.url().replace(shopUrl, '') };
            console.log(`INFO viewer plugin configuration (${locale}): shown=${configFields > 0}`);
            await context.close();
        }
    } finally {
        await userLocale(agentId, agentLocale).catch((error) => console.error(`Could not restore the agent user's locale: ${error.message}`));
        await browser.close();
        await restoreKeptRows().catch((error) => console.error(`Could not restore the rows kept aside (${keptRowsPath}): ${error.message}`));
        await teardown({ quiet: false }).catch((error) => console.error(`Teardown failed: ${error.message}`));
        if (othersBefore !== null) {
            const othersAfter = await otherPlacementRows().catch((error) => [`could not read: ${error.message}`]);
            const before = othersBefore.map((row) => JSON.stringify(row));
            const after = othersAfter.map((row) => JSON.stringify(row));
            check('placement rows of other sales channels unchanged after the restore', JSON.stringify(before) === JSON.stringify(after), {
                rows: before.length, missing: before.filter((row) => !after.includes(row)), added: after.filter((row) => !before.includes(row)),
            });
        }
        const localeAfter = (await api('GET', '/_info/me').catch(() => null))?.data?.localeId ?? null;
        check('agent user\'s locale restored', localeAfter === agentLocale, { before: agentLocale, after: localeAfter });
        const globalAfter = await readTracking(null).catch(() => 'unknown');
        if (globalAfter !== globalTrackingBefore) {
            console.error(`The global counting setting changed (${globalTrackingBefore} -> ${globalAfter}).`);
        }
        writeFileSync(join(outDir, 'results.json'), JSON.stringify({ checks: results, info }, null, 2));
        const failed = Object.entries(results).filter(([, result]) => !result.ok).map(([name]) => name);
        console.log(`Results: ${join(outDir, 'results.json')}; ${Object.keys(results).length - failed.length} of ${Object.keys(results).length} checks passed, ${failed.length} failed, ${Object.keys(info).length} informational`);
        process.exitCode = failed.length > 0 ? 1 : 0;
    }
}

// ---------------------------------------------------------------- teardown

async function teardown({ quiet = false } = {}) {
    guardHost();
    const step = async (name, fn) => {
        try {
            await fn();
        } catch (error) {
            if (!quiet) {
                console.error(`Teardown ${name}: ${error.message}`);
            }
        }
    };
    await step('viewer user', () => api('DELETE', `/user/${ids.viewerUser}`, undefined, { scope: 'user-verified' }));
    await step('viewer role', () => api('DELETE', `/acl-role/${ids.viewerRole}`, undefined, { scope: 'user-verified' }));
    await step('counting override', () => api('POST', '/_action/system-config/batch', { [ids.channel]: { [CONFIG_KEY]: null } }));
    await step('placement settings', async () => {
        const settings = await search('mn-recommendation-placement-setting', { limit: 100, filter: [{ type: 'equals', field: 'salesChannelId', value: ids.channel }] });
        await sync([{ entity: 'mn_recommendation_placement_setting', action: 'delete', payload: settings.map((setting) => ({ id: setting.id })) }]);
    });
    // carts have no sales channel column; the API session rows go with the channel (ON DELETE CASCADE)
    await step('carts and statistics', () => sql([
        `DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE sales_channel_id = 0x${ids.channel});`,
        `DELETE FROM sales_channel_api_context WHERE sales_channel_id = 0x${ids.channel};`,
        `DELETE FROM mn_recommendation_daily_stat WHERE setup_id = 0x${ids.setup};`,
        `DELETE FROM mn_recommendation_monthly_stat WHERE setup_id = 0x${ids.setup};`,
        `DELETE FROM mn_recommendation_order_line_origin WHERE setup_id = 0x${ids.setup};`,
    ].join(' ')));
    await step('products', () => sync([{ entity: 'product', action: 'delete', payload: ids.products.map((value) => ({ id: value })) }]));
    await step('manufacturer and setup', () => sync([
        { entity: 'product_manufacturer', action: 'delete', payload: [{ id: ids.manufacturer }] },
        { entity: 'mn_recommendation_setup', action: 'delete', payload: [{ id: ids.setup }] },
    ]));
    await step('sales channel', () => api('DELETE', `/sales-channel/${ids.channel}`));
    if (!quiet) {
        const left = await search('sales-channel', { ids: [ids.channel] }).catch(() => []);
        const setups = await search('mn-recommendation-setup', { ids: [ids.setup] }).catch(() => []);
        const users = await search('user', { ids: [ids.viewerUser] }).catch(() => []);
        console.log(`Teardown done: channel left ${left.length}, setup left ${setups.length}, viewer user left ${users.length}.`);
    }
}

// ---------------------------------------------------------------- main

const commands = {
    run,
    teardown: async () => {
        guardHost();
        await restoreKeptRows({ warnIfMissing: true });
        await teardown({ quiet: false });
    },
};
if (!commands[command]) {
    console.error(`Unknown command "${command}". See --help.`);
    process.exit(2);
}
commands[command]().catch((error) => {
    console.error(error.stack ?? error.message);
    process.exitCode = 1;
});
