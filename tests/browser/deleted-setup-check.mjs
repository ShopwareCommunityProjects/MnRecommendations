#!/usr/bin/env node
/*
 * Administration check of R4 (1.0.0 release, T3): a deleted setup never blocks the placements tab.
 * A setup is assigned to a placement in sales channel A and deleted; then a merchandiser changes the
 * same placement in sales channel B in the placements tab and saves. Expected: the save goes through
 * (read back through the Admin API) and A's row is switched off without a setup. Usage:
 * tests/browser/README.md.
 *
 * Only for a test shop: it writes through the Admin API and refuses any host other than localhost,
 * 127.0.0.1 or ::1. It changes two placement rows and restores them (also on failure); the restore is
 * a check of its own.
 */

import { createHash } from 'node:crypto';
import { createRequire } from 'node:module';
import { mkdirSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const HELP = `Usage: node tests/browser/deleted-setup-check.mjs run [options]

Commands:
  run        create two setups, assign one in channel A, delete it, change channel B in the
             placements tab, save, read back; restores the rows and deletes the setups afterwards
  --help     this text

Options:
  --shop-url=URL     shop base URL as reachable from where the script runs (default http://localhost);
                     sales channel A is the channel of this domain
  --channel-b=PATH   domain of sales channel B relative to the shop URL (default /mn-rec-s2, the second
                     storefront of tests/ci/seed.php)
  --placement=NAME   placement to use (default checkout; it must have a sales channel switch)
  --out=DIR          screenshots and results.json (default <tmp>/mn-deleted-setup-check)
  --result=FILE      also write the results to this file

Environment: ADMIN_USER, ADMIN_PASSWORD (an administration user with full rights; pass them with
docker exec --env-file, never on a command line).`;

const args = parseArgs(process.argv.slice(2));
const command = args._[0];
if (!command || args.help || command === '--help') {
    console.log(HELP);
    process.exit(0);
}

const shopUrl = String(args['shop-url'] ?? 'http://localhost').replace(/\/$/, '');
const channelBPath = String(args['channel-b'] ?? '/mn-rec-s2');
const placement = String(args.placement ?? 'checkout');
const outDir = resolve(String(args.out ?? join(tmpdir(), 'mn-deleted-setup-check')));
const resultFile = args.result ? resolve(String(args.result)) : null;

const id = (key) => createHash('md5').update('mn-deleted-setup-check:' + key).digest('hex');
const ids = { deleted: id('setup-deleted'), kept: id('setup-kept') };
const DELETED_NAME = 'MN-R4-CHECK deleted setup';
const KEPT_NAME = 'MN-R4-CHECK kept setup';
const DESKTOP_UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
const VIEWPORT = { width: 1440, height: 1000 };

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
    if (!['localhost', '127.0.0.1', '::1', '[::1]'].includes(host)) {
        throw new Error(`Refusing to write to the shop at ${host}: only localhost, 127.0.0.1 and ::1 are allowed.`);
    }
    console.log(`Target shop: ${shopUrl}`);
}

// ---------------------------------------------------------------- Admin API

let token = null;

async function login() {
    if (token) {
        return token;
    }
    const username = process.env.ADMIN_USER;
    const password = process.env.ADMIN_PASSWORD;
    if (!username || !password) {
        throw new Error('Set ADMIN_USER and ADMIN_PASSWORD (docker exec --env-file).');
    }
    const response = await fetch(`${shopUrl}/api/oauth/token`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ grant_type: 'password', client_id: 'administration', scope: 'write', username, password }),
    });
    if (!response.ok) {
        throw new Error(`Admin API login failed (${response.status}).`);
    }
    token = (await response.json()).access_token;
    return token;
}

async function api(method, path, body) {
    const response = await fetch(`${shopUrl}/api${path}`, {
        method,
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${await login()}` },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    const text = await response.text();
    if (!response.ok) {
        throw new Error(`${method} ${path}: ${response.status} ${text.slice(0, 1500)}`);
    }
    return text ? JSON.parse(text) : null;
}

const search = async (entity, criteria) => (await api('POST', `/search/${entity}`, criteria)).data;

async function sync(entity, action, payload) {
    if (payload.length > 0) {
        await api('POST', '/_action/sync', { op: { entity, action, payload } });
    }
}

/** Every placement row with the columns a restore must keep, in a stable order. */
async function allPlacementRows() {
    const rows = await search('mn-recommendation-placement-setting', { limit: 500, sort: [{ field: 'id', order: 'ASC' }] });
    return rows.map((row) => ({
        id: row.id, placement: row.placement, salesChannelId: row.salesChannelId, setupId: row.setupId ?? null, active: Boolean(row.active), boxSettings: row.boxSettings ?? null,
    }));
}

async function cellRow(salesChannelId) {
    const [row] = await search('mn-recommendation-placement-setting', { limit: 1, filter: [
        { type: 'equals', field: 'placement', value: placement }, { type: 'equals', field: 'salesChannelId', value: salesChannelId },
    ] });
    return row ? { id: row.id, setupId: row.setupId ?? null, active: Boolean(row.active) } : null;
}

async function channelOfDomain(url) {
    const [domain] = await search('sales-channel-domain', { limit: 1, filter: [{ type: 'equals', field: 'url', value: url }] });
    if (!domain) {
        throw new Error(`No sales channel domain ${url}.`);
    }
    return domain.salesChannelId;
}

// ---------------------------------------------------------------- browser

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

async function adminLogin(page) {
    await page.goto(`${shopUrl}/admin`, { waitUntil: 'load' });
    await page.waitForSelector('input[name="sw-field--username"], #sw-field--username', { timeout: 60000 });
    await page.locator('input[name="sw-field--username"], #sw-field--username').first().fill(process.env.ADMIN_USER);
    await page.locator('input[name="sw-field--password"], #sw-field--password').first().fill(process.env.ADMIN_PASSWORD);
    await page.locator('.sw-login__login-action, button[type="submit"]').first().click();
    await page.waitForSelector('.sw-admin-menu, .sw-dashboard-index', { timeout: 60000 });
    await page.addStyleTag({ content: '.sf-toolbar, .sf-minitoolbar { display: none !important; }' });
    await page.waitForTimeout(1500);
}

// ---------------------------------------------------------------- the check

async function run() {
    guardHost();
    mkdirSync(outDir, { recursive: true });
    const checks = {};
    const info = {};
    const check = (name, ok, details) => {
        checks[name] = { ok: Boolean(ok), details };
        console.log(`${ok ? 'PASS' : 'FAIL'} ${name}: ${JSON.stringify(details)}`);
    };

    const channelA = await channelOfDomain(shopUrl);
    const channelB = await channelOfDomain(shopUrl + channelBPath);
    if (channelA === channelB) {
        throw new Error('Sales channels A and B are the same.');
    }
    info.channels = { placement, channelA, channelB };

    // snapshot before anything changes: the restore must give back exactly these rows
    const before = await allPlacementRows();
    info['active rows without a setup before the check (other cells)'] = before.filter((row) => row.active && row.setupId === null);

    const { chromium } = await loadPlaywright();
    const browser = await chromium.launch({ headless: true });
    try {
        // two setups: one to delete (assigned in A), one to choose in B
        await sync('mn_recommendation_setup', 'upsert', [
            { id: ids.deleted, name: DELETED_NAME, type: 'recentlyViewed', maxProducts: 8, active: true },
            { id: ids.kept, name: KEPT_NAME, type: 'recentlyViewed', maxProducts: 8, active: true },
        ]);
        // A: the deleted-to-be setup, active (the cell keeps its row id if it has one)
        const existingA = await cellRow(channelA);
        await sync('mn_recommendation_placement_setting', 'upsert', [{
            id: existingA?.id ?? id('row-a'), placement, salesChannelId: channelA, setupId: ids.deleted, active: true,
        }]);
        // B: start from a known state (no setup, off), so choosing the kept setup is a change
        const existingB = await cellRow(channelB);
        if (existingB) {
            await sync('mn_recommendation_placement_setting', 'delete', [{ id: existingB.id }]);
        }
        const assignedA = await cellRow(channelA);
        info['A after the assignment'] = assignedA;

        // delete the setup with the agent user, as the setup list's delete does (DELETE /api/mn-recommendation-setup/<id>)
        await api('DELETE', `/mn-recommendation-setup/${ids.deleted}`);
        const deletedSetup = await search('mn-recommendation-setup', { ids: [ids.deleted] });
        const rowAAfterDelete = await cellRow(channelA);
        info['A after the delete'] = rowAAfterDelete;

        // the placements tab: change B, save
        const context = await browser.newContext({ viewport: VIEWPORT, userAgent: DESKTOP_UA });
        const page = await context.newPage();
        const pageErrors = [];
        page.on('pageerror', (error) => pageErrors.push(error.message));
        await adminLogin(page);
        await page.evaluate(() => {
            window.location.hash = '#/mn/recommendations/placements';
        });
        await page.waitForSelector('.mn-recommendations-placements__card', { timeout: 60000 });
        await page.waitForTimeout(2000);

        const rowB = page.locator(`.mn-recommendations-placements__row[data-placement="${placement}"][data-sales-channel-id="${channelB}"]`);
        await rowB.scrollIntoViewIfNeeded();
        await rowB.locator('.mn-recommendations-placements__setup .mt-select__selection').first().click();
        const searchInput = rowB.locator('.mn-recommendations-placements__setup input').first();
        await searchInput.fill(KEPT_NAME).catch(() => {});
        await page.waitForTimeout(800);
        await page.locator('.mt-select-result').filter({ hasText: KEPT_NAME }).first().click();
        await page.waitForTimeout(800);
        if (!(await rowB.locator('.mn-recommendations-placements__active input').first().isChecked())) {
            await rowB.locator('.mn-recommendations-placements__active label').first().click();
            await page.waitForTimeout(300);
        }
        await page.screenshot({ path: join(outDir, 'before-save.png') });
        await page.locator('.mn-recommendations-list__save-placements').click();
        await page.waitForTimeout(3500);
        const notifications = (await page.locator('.mt-toast-notification, .sw-alert--error, .sw-notification-center').allInnerTexts().catch(() => [])).map((text) => text.trim()).filter(Boolean);
        const rowAError = (await page.locator(`.mn-recommendations-placements__row[data-placement="${placement}"][data-sales-channel-id="${channelA}"] .mt-field__error, .mn-recommendations-placements__row[data-placement="${placement}"][data-sales-channel-id="${channelA}"] .sw-field__error`).allInnerTexts().catch(() => [])).map((text) => text.trim()).filter(Boolean);
        await page.screenshot({ path: join(outDir, 'after-save.png') });
        await context.close();

        const rowBSaved = await cellRow(channelB);
        const rowA = await cellRow(channelA);
        check('setup deleted', deletedSetup.length === 0 && assignedA?.setupId === ids.deleted && assignedA?.active === true, { assignedA, setupsLeft: deletedSetup.length });
        check('the tab saved the change in channel B (read back through the Admin API)', rowBSaved?.setupId === ids.kept && rowBSaved?.active === true, { rowB: rowBSaved, notifications, rowAError, pageErrors });
        check('channel A\'s row is switched off without a setup', rowA !== null && rowA.active === false && rowA.setupId === null, { rowA });
    } finally {
        await browser.close();
        // restore: the two cells as they were, then the setups
        const restoreErrors = [];
        const step = async (name, fn) => {
            try {
                await fn();
            } catch (error) {
                restoreErrors.push(`${name}: ${error.message}`);
            }
        };
        const original = (channel) => before.find((row) => row.placement === placement && row.salesChannelId === channel) ?? null;
        for (const channel of [channelA, channelB]) {
            await step(`cell ${channel}`, async () => {
                const current = await cellRow(channel);
                if (current) {
                    await sync('mn_recommendation_placement_setting', 'delete', [{ id: current.id }]);
                }
                const row = original(channel);
                if (row) {
                    // never write back an active row without a setup (the state R4 removes)
                    await sync('mn_recommendation_placement_setting', 'upsert', [{ ...row, active: row.active && row.setupId !== null }]);
                }
            });
        }
        await step('setups', () => sync('mn_recommendation_setup', 'delete', [{ id: ids.deleted }, { id: ids.kept }]));
        const after = await allPlacementRows().catch((error) => {
            restoreErrors.push(`read: ${error.message}`);
            return null;
        });
        const setupsLeft = await search('mn-recommendation-setup', { ids: [ids.deleted, ids.kept] }).catch(() => null);
        // expected: the snapshot, except that a changed cell that was active without a setup comes back switched off
        const expected = (row) => (row.placement === placement && [channelA, channelB].includes(row.salesChannelId) ? { ...row, active: row.active && row.setupId !== null } : row);
        const beforeRows = before.map((row) => JSON.stringify(expected(row)));
        const afterRows = after === null ? [] : after.map((row) => JSON.stringify(row));
        check('every placement row restored, check setups deleted', after !== null && restoreErrors.length === 0 && JSON.stringify(beforeRows) === JSON.stringify(afterRows) && setupsLeft?.length === 0, {
            rows: beforeRows.length,
            missing: beforeRows.filter((row) => !afterRows.includes(row)),
            added: afterRows.filter((row) => !beforeRows.includes(row)),
            setupsLeft: setupsLeft?.length ?? 'unknown',
            restoreErrors,
        });

        const failed = Object.entries(checks).filter(([, result]) => !result.ok).map(([name]) => name);
        const result = { date: new Date().toISOString(), shopUrl, checks, info, passed: Object.keys(checks).length - failed.length, failed: failed.length };
        writeFileSync(join(outDir, 'results.json'), JSON.stringify(result, null, 2));
        if (resultFile) {
            writeFileSync(resultFile, JSON.stringify(result, null, 2));
        }
        console.log(`Results: ${join(outDir, 'results.json')}; ${result.passed} of ${Object.keys(checks).length} checks passed, ${failed.length} failed`);
        process.exitCode = failed.length > 0 ? 1 : 0;
    }
}

if (command !== 'run') {
    console.error(`Unknown command "${command}". See --help.`);
    process.exit(2);
}
run().catch((error) => {
    console.error(error.stack ?? error.message);
    process.exitCode = 1;
});
