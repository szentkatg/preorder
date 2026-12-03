// Real generated admin page and local assets. No application/business writes.
// First capture ColumnPresetTest with COLUMN_PRESETS_CAPTURE=1.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = process.cwd();
const fixture = path.join(root, '.tmp/column-presets-qa');
const html = fs.readFileSync(path.join(fixture, 'page.html'), 'utf8');
const browser = await chromium.launch({ executablePath: process.env.PRICING_TEST_BROWSER, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, serviceWorkers: 'block' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.hostname !== 'localhost') return route.abort();
        if (url.pathname === '/admin/pricing-cost-calculations') return route.fulfill({ contentType: 'text/html', body: html });
        if (url.pathname === '/livewire/update') {
            const payload = request.postDataJSON();
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ components: payload.components.map(component => ({
                snapshot: component.snapshot, effects: { returns: component.calls.map(() => null) },
            })), assets: [] }) });
        }
        const file = url.pathname === '/livewire/livewire.min.js'
            ? path.join(root, 'vendor/livewire/livewire/dist/livewire.min.js')
            : path.resolve(root, 'public', '.' + decodeURIComponent(url.pathname));
        if (!file.startsWith(root + path.sep) || !fs.existsSync(file) || !fs.statSync(file).isFile()) return route.fulfill({ status:404, body:'' });
        return route.fulfill({ contentType: {'.css':'text/css','.js':'application/javascript','.woff2':'font/woff2'}[path.extname(file)] || 'application/octet-stream', body:fs.readFileSync(file) });
    });
    await page.goto('http://localhost/admin/pricing-cost-calculations', { waitUntil: 'networkidle' });
    const header = page.locator('th.fi-ta-header-cell-calculated-price');
    await header.locator('[data-pricing-column-resizer]').waitFor();
    const componentId = await header.evaluate(el => el.closest('[wire\\:id]').getAttribute('wire:id'));
    const storageKey = await header.evaluate(el => el.closest('[data-pricing-resizable-columns]').dataset.pricingStorageKey);
    const loadWidths = async (id, widths) => {
        await page.evaluate(({ componentId, widths }) => document.dispatchEvent(new CustomEvent('admin-column-preset-loaded', {
            detail: { componentId, widths },
        })), { componentId:id, widths });
        await page.waitForTimeout(150);
    };
    await loadWidths(componentId, { 'calculated-price':350 });
    assert.equal(await header.getAttribute('data-pricing-column-width'), '350');
    await loadWidths('a-different-table', { 'calculated-price':777 });
    assert.equal(await header.getAttribute('data-pricing-column-width'), '350', 'An unrelated table event must be ignored');
    await loadWidths(componentId, { 'calculated-price':187 });
    assert.equal(await header.getAttribute('data-pricing-column-width'), '187', 'Loaded width replaces the browser cache');
    assert.deepEqual(await page.evaluate(key => JSON.parse(localStorage.getItem(key)), storageKey), { 'calculated-price':187 });
    await loadWidths(componentId, {});
    assert.deepEqual(await page.evaluate(key => JSON.parse(localStorage.getItem(key)), storageKey), {}, 'An empty layout clears previously stored widths');
    await loadWidths(componentId, { 'calculated-price':187 });
    await page.getByRole('button', { name:'Oszlopnézetek', exact:true }).click();
    for (const name of ['Oszlopnézet betöltése', 'Aktuális nézet mentése új néven', 'Saját nézet felülírása / átnevezése', 'Saját nézet törlése']) {
        await page.getByRole('button', { name, exact:true }).waitFor({ state:'visible' });
    }
    await page.waitForTimeout(350);
    await page.screenshot({ path:path.join(fixture, 'menu.png') });
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ passed:true, toolbar_actions:4, width_round_trip:true, empty_widths_reset:true, unrelated_table_ignored:true }));
} finally {
    await browser.close();
}
