#!/usr/bin/env node
/*
 * Measures the recommendation sliders in a browser (R7, R6): items visible per row and the
 * highest product box, per place and window width. Also creates and removes a throwaway
 * storefront sales channel with its own data to measure on. Usage: tests/visual/README.md.
 *
 * Only for a test shop. Every command except `measure` writes through the Admin API.
 */

import { createHash, randomBytes } from 'node:crypto';
import { createRequire } from 'node:module';
import { existsSync, readFileSync, writeFileSync, unlinkSync, mkdirSync, chmodSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const HELP = `Usage: node tests/visual/measure-boxes.mjs <command> [options]

Commands:
  setup      create (or update) the throwaway sales channel and its data through the Admin API
  theme      assign a theme to the throwaway channel (compiles it): --theme=<technical name>
  measure    open the places in Chromium and report items per row and box heights
  teardown   delete the throwaway channel and all of its data
  --help     this text

Options:
  --shop-url=URL        shop base URL as reachable from where the script runs (default http://localhost)
  --path=/mn-visual     domain path of the throwaway channel (setup)
  --language=LOCALE     storefront language of the throwaway channel, e.g. de-DE (setup; default: the first
                        storefront channel's language). Sets the channel's language and the domain's snippet set
  --skip-graduated      setup without the graduated-prices product when the shop has no "Always valid" rule
  --allow-remote        allow a shop host other than localhost, 127.0.0.1 or *.local (setup, theme, teardown)
  --state=FILE          state file with ids and the customer's password (default <tmp>/mn-visual-state.json, mode 0600)
  --places=LIST         auto,cart,confirm,element,offcanvas (default auto,cart,confirm,element)
  --widths=LIST         window widths in px (default 1280,390)
  --label=TEXT          label for the report, e.g. the theme (default: the channel's theme from the state file)
  --css=FILE            inject this stylesheet into every page (prototype styles)
  --compact-slider=W,G  rewrite the recommendation sliders' options to productboxMinWidth W px and gutter G
                        and add the class mn-recommendations-compact to their root (prototype of the compact size)
  --click               R6: click the price area of the first box per place and report whether the product page opened
  --screenshots=DIR     write one screenshot per place and width
  --json=FILE           write the raw results as JSON
  --explain             print the element heights of the highest visible box per place
  --headed              show the browser

Environment:
  MN_VISUAL_ADMIN_USER, MN_VISUAL_ADMIN_PASSWORD   Admin API user (setup, theme, teardown)
  PLAYWRIGHT_CORE                                   directory of the playwright-core package if not resolvable from here

R7 (compact with image, name and price): at 1280 px at least 6 per row and no box higher than 250 px;
at 390 px at least 2 per row. Applies to the automatic block, the cart and confirm main column, and the
element in boxed and full-width sections; not to the off-canvas cart.`;

const args = parseArgs(process.argv.slice(2));
const command = args._[0];

if (!command || args.help || command === '--help') {
    console.log(HELP);
    process.exit(0);
}

const shopUrl = String(args['shop-url'] ?? 'http://localhost').replace(/\/$/, '');
const statePath = resolve(String(args.state ?? join(tmpdir(), 'mn-visual-state.json')));

const id = (key) => createHash('md5').update('mn-visual:' + key).digest('hex');
const STOREFRONT_TYPE = '8a243080f92e4c719546314b577cf82b';
const PRODUCT_COUNT = 16;

// Writes go to a test shop only: refuse other hosts unless --allow-remote, and always say where they go.
function guardHost() {
    const host = new URL(shopUrl).hostname;
    const local = host === 'localhost' || host === '127.0.0.1' || host.endsWith('.local');
    console.log(`Target shop: ${shopUrl} (host ${host})`);
    if (!local && !args['allow-remote']) {
        throw new Error(`Refusing to write to ${host}: only localhost, 127.0.0.1 and *.local are allowed without --allow-remote.`);
    }
}

// ---------------------------------------------------------------- arguments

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

function list(value, fallback) {
    return String(value ?? fallback).split(',').map((v) => v.trim()).filter(Boolean);
}

// ---------------------------------------------------------------- Admin API

let token = null;

async function api(method, path, body) {
    if (!token) {
        const user = process.env.MN_VISUAL_ADMIN_USER;
        const password = process.env.MN_VISUAL_ADMIN_PASSWORD;
        if (!user || !password) {
            throw new Error('Set MN_VISUAL_ADMIN_USER and MN_VISUAL_ADMIN_PASSWORD (Admin API user).');
        }
        const response = await fetch(`${shopUrl}/api/oauth/token`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ grant_type: 'password', client_id: 'administration', scopes: 'write', username: user, password }),
        });
        if (!response.ok) {
            throw new Error(`Admin API login failed (${response.status}).`);
        }
        token = (await response.json()).access_token;
    }

    const response = await fetch(`${shopUrl}/api${path}`, {
        method,
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${token}` },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    const text = await response.text();
    if (!response.ok) {
        throw new Error(`${method} ${path}: ${response.status} ${text.slice(0, 2000)}`);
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

// ---------------------------------------------------------------- setup

const PRODUCT_NAMES = [
    'Linen cushion cover',
    'Hand-thrown stoneware mug with speckled glaze',
    'Oak side table',
    'Wool throw, herringbone, extra large 150 × 200 cm',
    'Brass desk lamp',
    'Ceramic vase "Dune", tall, matt sand',
    'Walnut serving board',
    'Organic cotton bath towel set of two',
    'Rattan basket',
    'Glass carafe',
    'Recycled leather notebook cover with elastic band and pen loop',
    'Beeswax candle trio',
    'Felt plant pot',
    'Stoneware dinner plate',
    'Wall hook, powder-coated steel, black',
    'Cork trivet',
];

// extra price shapes (after the 16 above): list price + regulation price; regulation price + reference price
const EXTRA_NAMES = ['Jute rug, natural, 120 × 180 cm', 'Olive oil soap refill bottle'];

async function setup() {
    guardHost();
    const [base] = await search('sales-channel', {
        limit: 1,
        filter: [{ type: 'equals', field: 'typeId', value: STOREFRONT_TYPE }],
        sort: [{ field: 'createdAt', order: 'ASC' }],
        associations: { domains: {} },
    });
    if (!base) {
        throw new Error('No storefront sales channel to copy the defaults from.');
    }
    const baseDomain = base.domains.find((d) => d.languageId === base.languageId) ?? base.domains[0];

    const [tax] = await search('tax', { limit: 1, sort: [{ field: 'position', order: 'ASC' }] });
    const [salutation] = await search('salutation', { limit: 1 });
    const unit = { id: id('unit') };
    const [rule] = await search('rule', { limit: 1, filter: [{ type: 'contains', field: 'name', value: 'Always valid' }] });
    if (!rule && !args['skip-graduated']) {
        throw new Error('No rule named "Always valid …" for the graduated-prices product ("From" price). Create one, or pass --skip-graduated to measure without that shape.');
    }
    if (!rule) {
        console.warn('WARNING: no "Always valid" rule: the graduated-prices product ("From" price) is left out.');
    }

    // storefront language: the domain's language and the snippet set of the same locale
    let languageId = base.languageId;
    let snippetSetId = baseDomain.snippetSetId;
    let locale = null;
    if (args.language) {
        locale = String(args.language);
        const [language] = await search('language', { limit: 1, filter: [{ type: 'equals', field: 'locale.code', value: locale }] });
        const [snippetSet] = await search('snippet-set', { limit: 1, filter: [{ type: 'equals', field: 'iso', value: locale }] });
        if (!language || !snippetSet) {
            throw new Error(`No language or snippet set for ${locale} in the shop.`);
        }
        languageId = language.id;
        snippetSetId = snippetSet.id;
    }
    const media = await search('media', {
        limit: PRODUCT_COUNT,
        filter: [
            { type: 'prefix', field: 'mimeType', value: 'image/' },
            { type: 'equals', field: 'mediaFolder.defaultFolder.entity', value: 'product' },
        ],
        sort: [{ field: 'createdAt', order: 'ASC' }],
    });
    if (media.length === 0) {
        throw new Error('No product images in the shop to use as covers.');
    }

    const salesChannelId = id('sales-channel');
    const rootId = id('category-root');
    const categoryId = id('category-products');
    const layoutId = id('cms-pdp');
    const ruleBasedId = id('setup-rule-based');
    const recentlyViewedId = id('setup-recently-viewed');
    const customerId = id('customer');
    const addressId = id('customer-address');
    const url = shopUrl + (args.path ?? '/mn-visual');

    const old = existsSync(statePath) ? JSON.parse(readFileSync(statePath, 'utf8')) : {};
    const password = old.customerPassword ?? randomBytes(18).toString('base64url');
    const gross = (n) => Math.round(n * 100) / 100;
    const amount = (value) => ({ currencyId: base.currencyId, gross: gross(value), net: gross(value / (1 + tax.taxRate / 100)), linked: true });
    const price = (value, listPrice, regulationPrice) => [{
        ...amount(value),
        ...(listPrice ? { listPrice: amount(listPrice) } : {}),
        ...(regulationPrice ? { regulationPrice: amount(regulationPrice) } : {}),
    }];

    // shapes that make a box taller: list price (1), graduated prices (2, "From"), reference price (3),
    // list + reference price (4), list + regulation price (16), regulation + reference price (17),
    // and a variant whose sibling is cheaper ("Variants from", parent below)
    const products = [...PRODUCT_NAMES, ...EXTRA_NAMES].map((name, index) => {
        const value = 9.9 + index * 7.35;
        const product = {
            id: id(`product-${index}`),
            productNumber: `MN-VISUAL-${String(index + 1).padStart(2, '0')}`,
            name: `MN-VISUAL ${name}`,
            stock: 100,
            active: true,
            taxId: tax.id,
            price: price(
                value,
                index === 1 || index === 4 || index === 16 ? gross(value * 1.3) : null,
                index === 16 || index === 17 ? gross(value * 1.1) : null,
            ),
            visibilities: [{ id: id(`visibility-${index}`), salesChannelId, visibility: 30 }],
            categories: [{ id: categoryId }],
            cmsPageId: layoutId,
            media: [{ id: id(`product-media-${index}`), mediaId: media[index % media.length].id, position: 0 }],
            coverId: id(`product-media-${index}`),
            ...(locale ? { translations: { [locale]: { name: `MN-VISUAL ${name}` } } } : {}),
        };
        if (index === 2 && rule) {
            product.prices = [
                { id: id('price-2-1'), ruleId: rule.id, quantityStart: 1, quantityEnd: 4, price: price(value) },
                { id: id('price-2-5'), ruleId: rule.id, quantityStart: 5, price: price(value * 0.8) },
            ];
        }
        if (index === 3 || index === 4 || index === 17) {
            Object.assign(product, { unitId: unit.id, purchaseUnit: 0.75, referenceUnit: 1 });
        }
        return product;
    });

    // a parent with two variants of different prices: the dearer variant's box shows "Variants from"
    const parentId = id('product-parent');
    const variantIds = [id('variant-s'), id('variant-m')];
    const sizeGroup = { id: id('group-size'), name: 'MN-VISUAL size', options: [{ id: id('option-s'), name: 'S' }, { id: id('option-m'), name: 'M' }] };
    products.push({
        id: parentId,
        productNumber: 'MN-VISUAL-20',
        name: 'MN-VISUAL Linen bed sheet',
        stock: 100,
        active: true,
        taxId: tax.id,
        price: price(39.9),
        visibilities: [{ id: id('visibility-parent'), salesChannelId, visibility: 30 }],
        categories: [{ id: categoryId }],
        cmsPageId: layoutId,
        media: [{ id: id('product-media-parent'), mediaId: media[0].id, position: 0 }],
        coverId: id('product-media-parent'),
        configuratorSettings: [{ id: id('config-s'), optionId: id('option-s') }, { id: id('config-m'), optionId: id('option-m') }],
        children: [
            { id: variantIds[0], productNumber: 'MN-VISUAL-20-S', stock: 100, price: price(39.9), options: [{ id: id('option-s') }] },
            { id: variantIds[1], productNumber: 'MN-VISUAL-20-M', stock: 100, price: price(59.9), options: [{ id: id('option-m') }] },
        ],
    });

    const elementBlock = (key, sizingMode, position) => ({
        id: id(`cms-section-${key}`),
        type: 'default',
        sizingMode,
        position,
        blocks: [{
            id: id(`cms-block-${key}`),
            type: 'mn-recommendations',
            position: 0,
            sectionPosition: 'main',
            slots: [{
                id: id(`cms-slot-${key}`),
                type: 'mn-recommendations',
                slot: 'recommendations',
                config: {
                    setupId: { source: 'static', value: ruleBasedId },
                    source: { source: 'static', value: 'fixed' },
                    boxLayout: { source: 'static', value: 'standard' },
                    displayMode: { source: 'static', value: 'standard' },
                    elMinWidth: { source: 'static', value: '300px' },
                },
            }],
        }],
    });

    console.log('Writing setups, layout and categories ...');
    await sync([
        { entity: 'unit', action: 'upsert', payload: [{ id: unit.id, shortCode: 'l', name: 'litre', ...(locale ? { translations: { [locale]: { shortCode: 'l', name: locale.startsWith('de') ? 'Liter' : 'litre' } } } : {}) }] },
        { entity: 'property_group', action: 'upsert', payload: [sizeGroup] },
        { entity: 'mn_recommendation_setup', action: 'upsert', payload: [
            { id: ruleBasedId, name: 'MN-VISUAL ruleBased', type: 'ruleBased', config: { v: 1, rules: [{ type: 'sameCategory' }] }, maxProducts: 24, active: true, excludeInCart: true, heading: 'MN-VISUAL You may also like' },
            { id: recentlyViewedId, name: 'MN-VISUAL recentlyViewed', type: 'recentlyViewed', config: { v: 1 }, maxProducts: 24, active: true, heading: 'MN-VISUAL Recently viewed' },
        ] },
        { entity: 'cms_page', action: 'upsert', payload: [
            { id: layoutId, name: 'MN-VISUAL product page', type: 'product_detail', sections: [elementBlock('boxed', 'boxed', 0), elementBlock('full', 'full_width', 1)] },
        ] },
        { entity: 'category', action: 'upsert', payload: [
            { id: rootId, name: 'MN-VISUAL root', active: true },
            { id: categoryId, parentId: rootId, name: 'MN-VISUAL products', active: true },
        ] },
    ]);

    console.log('Writing the sales channel ...');
    const exists = (await searchIds('sales-channel', { ids: [salesChannelId] })).length > 0;
    const created = exists ? {} : {
        typeId: STOREFRONT_TYPE,
        name: 'MN-VISUAL throwaway storefront',
        accessKey: (await api('GET', '/_action/access-key/sales-channel')).accessKey,
    };
    {
        await sync([{ entity: 'sales_channel', action: 'upsert', payload: [{
            id: salesChannelId,
            ...created,
            active: true,
            languageId,
            currencyId: base.currencyId,
            paymentMethodId: base.paymentMethodId,
            shippingMethodId: base.shippingMethodId,
            countryId: base.countryId,
            customerGroupId: base.customerGroupId,
            navigationCategoryId: rootId,
            languages: [{ id: languageId }],
            currencies: [{ id: base.currencyId }],
            paymentMethods: [{ id: base.paymentMethodId }],
            shippingMethods: [{ id: base.shippingMethodId }],
            countries: [{ id: base.countryId }],
            domains: [{ id: id('domain'), url, languageId, currencyId: base.currencyId, snippetSetId }],
        }] }]);
    }

    console.log('Writing products, placement settings and the customer ...');
    await sync([
        { entity: 'product', action: 'upsert', payload: products },
        { entity: 'mn_recommendation_placement_setting', action: 'upsert', payload: [
            ['cart', ruleBasedId], ['offcanvasCart', ruleBasedId], ['checkout', ruleBasedId], ['autoRecentlyViewed', recentlyViewedId],
        ].map(([placement, setupId]) => ({ id: id(`placement-${placement}`), placement, salesChannelId, setupId, active: true })) },
        { entity: 'customer', action: 'upsert', payload: [{
            id: customerId,
            salesChannelId,
            boundSalesChannelId: salesChannelId,
            groupId: base.customerGroupId,
            languageId,
            customerNumber: 'MN-VISUAL-1',
            salutationId: salutation.id,
            firstName: 'Visual',
            lastName: 'Check',
            email: 'mn-visual@example.com',
            password,
            defaultBillingAddressId: addressId,
            defaultShippingAddressId: addressId,
            addresses: [{ id: addressId, salutationId: salutation.id, firstName: 'Visual', lastName: 'Check', street: 'Teststraße 1', zipcode: '10115', city: 'Berlin', countryId: base.countryId }],
        }] },
    ]);

    writeState({
        ...old,
        shopUrl,
        url,
        salesChannelId,
        rootId,
        categoryId,
        layoutId,
        setupIds: [ruleBasedId, recentlyViewedId],
        productIds: products.map((p) => p.id),
        variantIds,
        propertyGroupId: sizeGroup.id,
        language: locale ?? 'default',
        customerId,
        customerEmail: 'mn-visual@example.com',
        customerPassword: password,
        theme: old.theme ?? null,
    });
    console.log(`Done. Channel ${salesChannelId} at ${url}. State: ${statePath}`);
    if (!old.theme) {
        console.log('Next: assign a theme (this compiles it), e.g. --theme=Storefront');
    }
}

async function assignTheme() {
    guardHost();
    const state = readState();
    const technicalName = String(args.theme ?? '');
    const [theme] = await search('theme', { limit: 1, filter: [{ type: 'equals', field: 'technicalName', value: technicalName }] });
    if (!theme) {
        throw new Error(`No theme with technical name "${technicalName}" (is its plugin installed and active?).`);
    }
    console.log(`Assigning and compiling ${technicalName} for ${state.salesChannelId} ...`);
    await api('POST', `/_action/theme/${theme.id}/assign/${state.salesChannelId}`);
    // the compiled directory (public/theme/<hash>) as the storefront links it; teardown lists it for removal
    const html = await (await fetch(`${state.url}/`)).text();
    const path = /\/theme\/([0-9a-f]{32})\/(?:css|js)\//.exec(html)?.[1] ?? null;
    const themePaths = [...new Set([...(state.themePaths ?? []), ...(path ? [path] : [])])];
    // asset directories public/theme/<theme id> belong to custom themes only: never list the default theme's
    const themeIds = [...new Set([...(state.themeIds ?? []), ...(technicalName === 'Storefront' ? [] : [theme.id])])];
    writeState({ ...state, theme: technicalName, themeId: theme.id, themePaths, themeIds });
    console.log(`Done. Compiled to public/theme/${path ?? '(not found in the storefront HTML)'}`);
}

// ---------------------------------------------------------------- teardown

async function teardown() {
    guardHost();
    const state = readState();
    const del = (entity, ids) => ({ entity, action: 'delete', payload: ids.map((value) => ({ id: value })) });
    const placementIds = await searchIds('mn-recommendation-placement-setting', { filter: [{ type: 'equals', field: 'salesChannelId', value: state.salesChannelId }] });
    const customerIds = await searchIds('customer', { filter: [{ type: 'equals', field: 'salesChannelId', value: state.salesChannelId }] });

    console.log('Deleting placement settings, customers and the sales channel ...');
    await sync([del('mn_recommendation_placement_setting', placementIds), del('customer', customerIds)]);
    const channel = await searchIds('sales-channel', { ids: [state.salesChannelId] });
    if (channel.length > 0) {
        await sync([del('sales_channel', [state.salesChannelId])]);
    }
    console.log('Deleting products, layout, categories and setups ...');
    await sync([del('product', [...(state.variantIds ?? []), ...state.productIds])]);
    await sync([del('unit', [id('unit')]), del('property_group', state.propertyGroupId ? [state.propertyGroupId] : [])]);
    await sync([del('category', [state.categoryId]), del('category', [state.rootId])]);
    await sync([del('cms_page', [state.layoutId]), del('mn_recommendation_setup', state.setupIds)]);
    unlinkSync(statePath);
    console.log('Done. Remove these compiled theme directories of the throwaway channel (shop root, public/theme/):');
    for (const path of state.themePaths ?? []) {
        console.log(`  public/theme/${path}`);
    }
    console.log('and, after uninstalling these custom themes, their asset directories (never the default theme\'s):');
    for (const themeId of state.themeIds ?? []) {
        console.log(`  public/theme/${themeId}`);
    }
    console.log('Then remove the theme plugins as described in tests/visual/README.md.');
}

// ---------------------------------------------------------------- measure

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

async function measure() {
    const state = readState();
    const places = list(args.places, 'auto,cart,confirm,element');
    const widths = list(args.widths, '1280,390').map(Number);
    const label = String(args.label ?? `${state.theme ?? 'unknown theme'} ${state.language ?? ''}`.trim());
    const css = (args.css ? readFileSync(String(args.css), 'utf8') : '') + '\n.sf-toolbar, .sf-toolbarreset, .sf-minitoolbar, .cookie-permission-container { display: none !important; }';
    const compact = args['compact-slider'] ? String(args['compact-slider']).split(',').map(Number) : null;
    if (args.screenshots) {
        mkdirSync(String(args.screenshots), { recursive: true });
    }

    const { chromium } = await loadPlaywright();
    const browser = await chromium.launch({ headless: !args.headed });
    const results = [];
    const host = new URL(state.url).hostname;
    const product = (n) => `${state.url}/detail/${state.productIds[n]}`;

    try {
        for (const width of widths) {
            const context = await browser.newContext({ viewport: { width, height: 900 }, deviceScaleFactor: 1 });
            await context.addCookies([
                { name: 'cookie-preference', value: '1', domain: host, path: '/' },
                { name: 'mn-recently-viewed', value: '1', domain: host, path: '/' },
            ]);
            if (compact) {
                await context.route('**/*', (route) => rewriteSlider(route, compact));
            }
            const page = await context.newPage();
            const open = async (target) => {
                await page.goto(target, { waitUntil: 'networkidle' });
                await page.addStyleTag({ content: css });
            };
            const run = async (place, selector) => {
                const found = await measurePlace(page, selector);
                if (found.length === 0) {
                    results.push({ label, width, place, missing: true });
                    return;
                }
                for (const item of found) {
                    const entry = { label, width, place: item.section ? `${place} (${item.section})` : place, ...item };
                    if (args.screenshots) {
                        const file = join(String(args.screenshots), `${label}-${width}-${entry.place}.png`.replace(/[^\w.-]+/g, '_'));
                        await page.locator(selector).nth(item.index).screenshot({ path: file }).catch(() => {});
                    }
                    results.push(entry);
                }
                if (args.click) {
                    results.at(-1).click = await clickPrice(page, selector);
                }
            };

            // product pages: record views for the automatic block (needs the consent cookie), measure the elements
            for (let n = places.includes('auto') ? state.productIds.length - 1 : -1; n >= 0; n--) {
                const recorded = page.waitForResponse((r) => r.url().includes('recently-viewed') && r.request().method() === 'POST', { timeout: 5000 }).catch(() => null);
                await page.goto(product(n), { waitUntil: 'domcontentloaded' });
                await recorded;
            }
            if (places.includes('element')) {
                await open(product(0));
                await run('element', '.cms-element-mn-recommendations .mn-recommendations');
            }
            if (places.includes('auto')) {
                await open(`${state.url}/navigation/${state.categoryId}`);
                await page.locator('[data-mn-recommendations-auto] .mn-recommendations').first().waitFor({ timeout: 10000 }).catch(() => {});
                await run('auto', '[data-mn-recommendations-auto] .mn-recommendations');
            }
            if (places.some((p) => ['cart', 'confirm', 'offcanvas'].includes(p))) {
                for (const n of [0, 1]) {
                    await addToCart(page, state.url, state.productIds[n]);
                }
            }
            if (places.includes('cart')) {
                await open(`${state.url}/checkout/cart`);
                await run('cart', '.mn-recommendations-placement-cart .mn-recommendations');
            }
            if (places.includes('offcanvas')) {
                await open(`${state.url}/navigation/${state.categoryId}`);
                await page.locator('[data-off-canvas-cart]').first().click();
                await page.locator('.offcanvas .mn-recommendations').first().waitFor({ timeout: 10000 }).catch(() => {});
                await page.waitForTimeout(800);
                await run('offcanvas', '.offcanvas .mn-recommendations');
            }
            if (places.includes('confirm')) {
                await login(page, state);
                await open(`${state.url}/checkout/confirm`);
                await run('confirm', '.mn-recommendations-placement-checkout .mn-recommendations');
            }
            await context.unrouteAll({ behavior: 'ignoreErrors' });
            await context.close();
        }
    } finally {
        await browser.close();
    }

    report(results);
    if (args.explain) {
        for (const r of results.filter((x) => x.explain)) {
            console.log(`\n${r.label} ${r.width} ${r.place}: highest box ${r.maxContentHeight}px\n${r.explain}`);
        }
    }
    if (args.json) {
        writeFileSync(String(args.json), JSON.stringify(results, null, 2));
    }
}

async function addToCart(page, url, productId) {
    const key = `lineItems[${productId}]`;
    const form = { [`${key}[id]`]: productId, [`${key}[type]`]: 'product', [`${key}[referencedId]`]: productId, [`${key}[quantity]`]: '1', [`${key}[stackable]`]: '1', [`${key}[removable]`]: '1' };
    const response = await page.request.post(`${url}/checkout/line-item/add`, { form, maxRedirects: 0 });
    if (response.status() >= 400) {
        throw new Error(`Adding a product to the cart failed (${response.status()}).`);
    }
}

async function login(page, state) {
    const response = await page.request.post(`${state.url}/account/login`, {
        form: { username: state.customerEmail, password: state.customerPassword },
        maxRedirects: 0,
    });
    if (response.status() >= 400) {
        throw new Error(`Customer login failed (${response.status()}).`);
    }
}

async function rewriteSlider(route, sizes) {
    try {
        await rewriteSliderResponse(route, sizes);
    } catch {
        // the page or context was closed while the request was in flight
        await route.continue().catch(() => {});
    }
}

async function rewriteSliderResponse(route, [minWidth, gutter]) {
    const request = route.request();
    if (!['document', 'xhr', 'fetch'].includes(request.resourceType()) || request.url().includes('/_wdt/')) {
        return route.continue();
    }
    const response = await route.fetch();
    const type = response.headers()['content-type'] ?? '';
    if (!type.includes('text/html')) {
        return route.fulfill({ response });
    }
    const decode = (s) => s.replace(/&quot;|&#0?34;|&#x22;/g, '"').replace(/&#0?39;|&#x27;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
    const encode = (s) => s.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    const parts = (await response.text()).split('class="mn-recommendations cms-element-product-slider"');
    const body = parts.map((part, index) => index === 0 ? part : part.replace(/data-product-slider-options="([^"]*)"/, (match, value) => {
        const options = JSON.parse(decode(value));
        options.productboxMinWidth = `${minWidth}px`;
        options.slider = { ...(options.slider ?? {}), gutter };
        return `data-product-slider-options="${encode(JSON.stringify(options))}"`;
    })).join('class="mn-recommendations mn-recommendations-compact cms-element-product-slider"');
    return route.fulfill({ response, body });
}

async function measurePlace(page, selector) {
    const count = await page.locator(selector).count();
    const out = [];
    for (let index = 0; index < count; index++) {
        const root = page.locator(selector).nth(index);
        await root.scrollIntoViewIfNeeded();
        await page.waitForFunction((el) => el.querySelector('.tns-outer, .tns-ovh') !== null, await root.elementHandle(), { timeout: 5000 }).catch(() => {});
        // lazy images of the visible boxes
        await page.waitForFunction((el) => [...el.querySelectorAll('.tns-slide-active img, .product-slider-item img')].every((img) => img.complete), await root.elementHandle(), { timeout: 5000 }).catch(() => {});
        await page.waitForTimeout(300);
        const data = await root.evaluate((el) => {
            const rect = (node) => node ? node.getBoundingClientRect() : null;
            const slider = el.querySelector('.product-slider');
            const window_ = el.querySelector('.tns-ovh') ?? slider;
            const view = rect(window_);
            const items = [...el.querySelectorAll('.product-slider-item')];
            // an item includes the slider's gutter: a box is visible when the box itself is inside the window
            const boxOf = (item) => item.querySelector('.product-box') ?? item;
            const visible = items.filter((item) => {
                const r = boxOf(item).getBoundingClientRect();
                return r.width > 0 && r.left >= view.left - 1 && r.right <= view.right + 1;
            });
            const boxes = visible.map(boxOf);
            // as shown (core stretches every box to the row's height) and the box's own content height
            const heights = boxes.map((box) => Math.round(box.getBoundingClientRect().height));
            const contentHeight = (box) => {
                const previous = box.style.height;
                box.style.height = 'auto';
                const value = Math.round(box.getBoundingClientRect().height);
                box.style.height = previous;
                return value;
            };
            // every recommended product, also those outside the first row (same box width)
            const all = items.map((item) => ({ name: boxOf(item).querySelector('.product-name')?.textContent.trim() ?? null, height: contentHeight(boxOf(item)) }));
            const natural = boxes.map((box) => {
                const previous = box.style.height;
                box.style.height = 'auto';
                const value = Math.round(box.getBoundingClientRect().height);
                box.style.height = previous;
                return value;
            });
            const style = slider ? getComputedStyle(slider) : null;
            const innerWidth = el.clientWidth - (style ? parseFloat(style.paddingLeft) + parseFloat(style.paddingRight) : 0);
            let configured = null;
            try {
                const instance = window.PluginManager.getPluginInstanceFromElement(slider, 'ProductSlider');
                configured = instance._slider.getInfo().items;
            } catch {
                configured = null;
            }
            let explain = null;
            if (boxes.length) {
                const tallest = boxes[natural.indexOf(Math.max(...natural))];
                const walk = (node, depth) => [...node.children].flatMap((child) => {
                    const cs = getComputedStyle(child);
                    if (depth > 4 || cs.display === 'none' || child.tagName === 'INPUT' || cs.position === 'absolute') {
                        return [];
                    }
                    const r = child.getBoundingClientRect();
                    const text = child.children.length ? '' : ` "${child.textContent.trim().replace(/\s+/g, ' ').slice(0, 40)}"`;
                    return [`${'  '.repeat(depth)}${child.tagName.toLowerCase()}.${[...child.classList].join('.')} ${Math.round(r.width)}x${Math.round(r.height)} margin ${cs.marginTop}/${cs.marginBottom} padding ${cs.paddingTop}/${cs.paddingBottom}${text}`, ...walk(child, depth + 1)];
                });
                explain = walk(tallest, 0).join('\n');
            }
            const first = boxes[0];
            const part = (sel) => first?.querySelector(sel) ? Math.round(first.querySelector(sel).getBoundingClientRect().height) : null;
            const section = el.closest('.cms-section-default, .cms-section-sidebar');
            return {
                section: section ? (section.classList.contains('full-width') ? 'full-width section' : 'boxed section') : null,
                pageWidth: document.documentElement.clientWidth,
                rootWidth: Math.round(el.getBoundingClientRect().width),
                innerWidth: Math.round(innerWidth),
                sliderPadding: style ? `${style.paddingLeft} ${style.paddingRight}` : null,
                products: items.length,
                configuredItems: configured,
                perRow: visible.length,
                boxWidth: first ? Math.round(first.getBoundingClientRect().width) : null,
                maxBoxHeight: heights.length ? Math.max(...heights) : null,
                maxContentHeight: natural.length ? Math.max(...natural) : null,
                minContentHeight: natural.length ? Math.min(...natural) : null,
                imageHeight: part('.product-image-wrapper'),
                nameHeight: part('.product-name'),
                priceHeight: part('.product-price-info'),
                actionHeight: part('.product-action'),
                compact: el.classList.contains('mn-recommendations-compact'),
                boxes: boxes.map((box, i) => ({ name: box.querySelector('.product-name')?.textContent.trim() ?? null, height: natural[i] })),
                allBoxes: all,
                maxContentHeightAll: all.length ? Math.max(...all.map((b) => b.height)) : null,
                explain,
            };
        });
        out.push({ index, ...data });
    }
    return out;
}

async function clickPrice(page, selector) {
    const before = page.url();
    const price = page.locator(`${selector} .tns-slide-active .product-price-info, ${selector} .product-slider-item .product-price-info`).first();
    // a mouse click at the price's centre, as a shopper would: whatever lies on top (e.g. a stretched link) receives it
    try {
        await price.scrollIntoViewIfNeeded({ timeout: 3000 });
        const area = await price.boundingBox();
        if (!area) {
            return 'no price area';
        }
        await page.mouse.click(area.x + area.width / 2, area.y + area.height / 2);
        await page.waitForLoadState('domcontentloaded');
        await page.waitForTimeout(1500);
    } catch {
        return 'not clickable';
    }
    const after = page.url();
    if (after === before) {
        return 'no navigation';
    }
    const isProductPage = await page.evaluate(() => document.body.classList.contains('is-ctl-product')).catch(() => false);
    await page.goBack().catch(() => {});
    return `${isProductPage ? 'product page' : 'other page'} ${new URL(after).pathname}`;
}

function report(results) {
    const rows = results.map((r) => {
        if (r.missing) {
            return `| ${r.label} | ${r.width} | ${r.place} | not rendered | | | | | | | |`;
        }
        const r7 = r.place.startsWith('offcanvas')
            ? 'n/a'
            : r.width >= 1280 ? (r.perRow >= 6 && Math.max(r.maxBoxHeight, r.maxContentHeightAll ?? 0) <= 250 ? 'met' : 'not met') : r.width <= 390 ? (r.perRow >= 2 ? 'met' : 'not met') : '';
        return `| ${r.label} | ${r.width} | ${r.place} | ${r.innerWidth} | ${r.perRow} (${r.configuredItems ?? '?'}) | ${r.boxWidth} | ${r.maxBoxHeight} (${r.maxContentHeight}) | ${r.maxContentHeightAll} | ${r.imageHeight ?? '–'} | ${r7} |${r.click ? ` ${r.click} |` : ' |'}`;
    });
    console.log('| Theme | Width | Place | Inner width | Per row (slider items) | Box width | Max box height (content) | Highest of all products | Image height | R7 | R6 click |');
    console.log('|---|---:|---|---:|---:|---:|---:|---:|---:|---|---|');
    console.log(rows.join('\n'));
}

// ---------------------------------------------------------------- main (last: the helpers above must be initialised)

try {
    switch (command) {
        case 'setup': await setup(); break;
        case 'theme': await assignTheme(); break;
        case 'measure': await measure(); break;
        case 'teardown': await teardown(); break;
        default:
            console.error(`Unknown command "${command}".\n\n${HELP}`);
            process.exit(2);
    }
} catch (error) {
    console.error(error instanceof Error ? error.message : error);
    process.exit(1);
}
