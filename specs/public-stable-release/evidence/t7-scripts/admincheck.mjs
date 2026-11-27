// T7 throwaway shop: the administration module after a README-only install. Uses dockware's own default admin login of the throwaway image; Playwright copied to /opt/pw.
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
const require = createRequire('/opt/pw/e2e/package.json');
const { chromium } = require('playwright-core');
const cfg = JSON.parse(readFileSync('/tmp/t7-config.json', 'utf8'));
const out = '/tmp/t7-admin';
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok, detail }); console.log(`${ok ? 'PASS' : 'FAIL'} ${name} ${detail}`); };
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
const errors = [];
page.on('pageerror', (e) => errors.push(String(e).slice(0, 200)));
try {
    await page.goto('http://localhost/admin', { waitUntil: 'load' });
    await page.waitForSelector('#sw-field--username, input[name="sw-field--username"]', { timeout: 90000 });
    await page.locator('#sw-field--username, input[name="sw-field--username"]').first().fill('admin');
    await page.locator('#sw-field--password, input[name="sw-field--password"]').first().fill('shopware');
    await page.locator('.sw-login__login-action, button[type="submit"]').first().click();
    await page.waitForSelector('.sw-admin-menu', { timeout: 90000 });
    await page.addStyleTag({ content: '.sf-toolbar, .sf-minitoolbar { display: none !important; }' });
    const menu = await page.locator('.sw-admin-menu').innerText();
    check('menu', true, '');
    await page.evaluate(() => { window.location.hash = '#/mn/recommendations/index'; });
    const listOk = await page.getByText('T7 same category').first().waitFor({ timeout: 60000 }).then(() => true, () => false);
    await page.screenshot({ path: `${out}/1-setups.png` });
    check('setups list shows the setup', listOk);
    await page.evaluate((id) => { window.location.hash = `#/mn/recommendations/detail/${id}/general`; }, cfg.setupId);
    const detailOk = await page.locator('input').filter({ hasText: '' }).first().waitFor({ timeout: 60000 }).then(async () => {
        await page.waitForTimeout(3000);
        return (await page.locator('input').evaluateAll((els) => els.map((e) => e.value))).includes('T7 same category');
    }, () => false);
    await page.screenshot({ path: `${out}/2-setup-detail.png` });
    check('setup detail shows the name', detailOk);
    await page.evaluate(() => { window.location.hash = '#/mn/recommendations/placements'; });
    const placementsOk = await page.waitForSelector('.mn-recommendations-placements', { timeout: 60000 }).then(() => true, () => false);
    await page.waitForTimeout(3000);
    check('placements tab renders', placementsOk);
    const cart = page.locator('.mn-recommendations-placements .mt-card, .mn-recommendations-placements .sw-card').filter({ has: page.getByText('Cart', { exact: true }) }).first();
    await cart.scrollIntoViewIfNeeded();
    await page.waitForTimeout(1000);
    await cart.screenshot({ path: `${out}/3-placements-cart.png` });
    const cartText = await cart.innerText();
    const cartValues = await cart.locator('input').evaluateAll((els) => els.map((e) => (e.type === 'checkbox' ? `checked:${e.checked}` : e.value)));
    check('cart card shows the setup chosen and active', (cartText.includes('T7 same category') || cartValues.includes('T7 same category')) && cartValues.includes('checked:true'), JSON.stringify(cartValues).slice(0, 300));
    await page.evaluate((id) => { window.location.hash = `#/sw/cms/detail/${id}`; }, cfg.pageId);
    const cmsOk = await page.waitForSelector('.sw-cms-detail', { timeout: 60000 }).then(() => true, () => false);
    await page.waitForTimeout(5000);
    await page.screenshot({ path: `${out}/4-layout.png` });
    const cmsText = cmsOk ? await page.locator('.sw-cms-detail').first().innerText() : '';
    const el = page.locator('.sw-cms-el-mn-recommendations').first();
    const elOk = await el.waitFor({ timeout: 30000 }).then(() => true, () => false);
    if (elOk) { await el.scrollIntoViewIfNeeded(); await page.waitForTimeout(1000); await el.screenshot({ path: `${out}/4-layout-element.png` }); }
    check('layout editor renders the Recommendations element', cmsOk && elOk, elOk ? (await el.innerText()).replace(/\s+/g, ' ').slice(0, 120) : '');
} catch (e) {
    check('script', false, String(e).slice(0, 300));
} finally {
    check('no page errors', errors.length === 0, errors.join(' | '));
    await browser.close();
}
process.exit(results.every((r) => r.ok) ? 0 : 1);
