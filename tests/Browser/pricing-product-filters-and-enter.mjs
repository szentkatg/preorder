// Isolated QA with real Filament/Livewire markup and local assets. No business-data writes.
// Capture using PRICING_PRODUCT_FILTER_QA=1 and PRICING_EDITOR_ENTER_QA=1 feature tests.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = process.cwd();
const read = file => fs.readFileSync(path.join(root, '.tmp', file), 'utf8');
const browser = await chromium.launch({ executablePath: process.env.PRICING_TEST_BROWSER, headless: true });
const errors = [];
const requests = [];
async function routePage(page, html) {
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.hostname !== 'localhost') return route.abort();
        if (url.pathname.startsWith('/admin/')) return route.fulfill({ contentType: 'text/html', body: html });
        if (url.pathname === '/livewire/update') {
            const payload = request.postDataJSON();
            requests.push(payload);
            const components = payload.components.map(component => {
                const snapshot = JSON.parse(component.snapshot);
                for (const [key, value] of Object.entries(component.updates || {})) {
                    const parts = key.split('.');
                    let target = snapshot.data;
                    for (const part of parts.slice(0, -1)) {
                        target = target[part];
                        if (Array.isArray(target) && target[1]?.s === 'arr') target = target[0];
                    }
                    target[parts.at(-1)] = value;
                }
                return { snapshot: JSON.stringify(snapshot), effects: { returns: component.calls.map(() => null) } };
            });
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ components, assets: [] }) });
        }
        const file = url.pathname === '/livewire/livewire.min.js'
            ? path.join(root, 'vendor/livewire/livewire/dist/livewire.min.js')
            : path.resolve(root, 'public', '.' + decodeURIComponent(url.pathname));
        if (!file.startsWith(root + path.sep) || !fs.existsSync(file) || !fs.statSync(file).isFile()) return route.fulfill({ status:404, body:'' });
        return route.fulfill({ contentType: {'.css':'text/css','.js':'application/javascript','.woff2':'font/woff2'}[path.extname(file)] || 'application/octet-stream', body:fs.readFileSync(file) });
    });
}
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, serviceWorkers: 'block' });
    const html = await page.evaluate(({ original, component, modal, snapshot }) => {
        const doc = new DOMParser().parseFromString(original, 'text/html');
        const element = new DOMParser().parseFromString(component, 'text/html').body.firstElementChild;
        element.setAttribute('wire:snapshot', snapshot);
        element.setAttribute('wire:effects', '{}');
        if (!element.querySelector('.product-pricing-editor')) element.insertAdjacentHTML('beforeend', modal);
        doc.querySelector('.fi-page[wire\\:id]').replaceWith(element);
        return '<!DOCTYPE html>' + doc.documentElement.outerHTML;
    }, { original: read('product-editor-enter-qa/page.html'), component: read('product-editor-enter-qa/component.html'),
        modal: read('product-editor-enter-qa/modal.html'), snapshot: read('product-editor-enter-qa/snapshot.json') });
    await routePage(page, html);
    await page.goto('http://localhost/admin/pricing-huf-retail-calculations', { waitUntil: 'networkidle' });
    await page.evaluate(() => {
        const modal = document.querySelector('.product-pricing-editor').closest('[role="dialog"]');
        window.dispatchEvent(new CustomEvent('open-modal', { detail: { id: modal.id } }));
    });
    const editor = page.locator('.product-pricing-editor');
    await editor.waitFor({ state: 'visible' });
    const form = editor.locator('xpath=ancestor::form');
    await form.evaluate(el => el.addEventListener('submit', () => { window.qaSubmitCount = (window.qaSubmitCount || 0) + 1; }));
    const inputs = [editor.locator('input[id^="pricing-purchase-"]:enabled').first(),
        editor.locator('input[id^="pricing-parameter-"]:enabled').first(),
        editor.locator('input[aria-label$="manuális ár"]').first()];
    const baseline = requests.length;
    for (const [index, input] of inputs.entries()) {
        const value = String(12.5 + index);
        await input.fill(value);
        await input.press('Enter');
        await page.waitForTimeout(1000);
        assert.equal(await input.inputValue(), value);
        assert.equal(await page.evaluate(() => window.qaSubmitCount || 0), 0, 'Enter in a numeric field must not submit the form');
        const before = requests.length;
        await input.press('Enter');
        await page.waitForTimeout(800);
        assert.equal(requests.length, before, 'Enter after the live preview must be a no-op');
    }
    const editRequests = requests.slice(baseline);
    assert.equal(editRequests.length, 3, 'Exactly one existing debounced update per changed field');
    assert.ok(editRequests.every(request => request.components.every(component => component.calls.length === 0)), 'Typing or Enter must never call save/approve');
    const save = form.getByRole('button', { name: 'Minden ár mentése és jóváhagyása', exact: true });
    await save.press('Enter');
    await page.waitForTimeout(400);
    assert.equal(await page.evaluate(() => window.qaSubmitCount), 1, 'Explicit keyboard activation of Save still works');
    assert.ok(requests.at(-1).components.some(component => component.calls.some(call => call.method === 'callMountedAction')));
    await page.close();

    const filters = await browser.newPage({ viewport: { width: 1440, height: 1000 }, serviceWorkers: 'block' });
    await routePage(filters, read('product-filters-qa/picker.html'));
    await filters.goto('http://localhost/admin/pricing-projects/1/products', { waitUntil: 'networkidle' });
    const panel = filters.locator('.pricing-project-product-filters');
    await filters.getByRole('button', { name: 'Szűrés', exact: true }).click();
    await panel.waitFor({ state: 'visible' });
    for (const width of [1440, 390]) {
        await filters.setViewportSize({ width, height: 900 });
        const layout = await panel.locator('[data-field-wrapper]').evaluateAll(fields => fields.map(field => {
            const label = field.querySelector('.fi-fo-field-label-col').getBoundingClientRect();
            const content = field.querySelector('.fi-fo-field-content-col').getBoundingClientRect();
            return { label: { left:label.left, right:label.right, top:label.top, bottom:label.bottom },
                content: { left:content.left, top:content.top, bottom:content.bottom } };
        }));
        assert.equal(layout.length, 5);
        assert.ok(layout.every(row => row.content.left >= row.label.right && row.label.top < row.content.bottom && row.content.top < row.label.bottom), 'Labels and selects share a row, including narrow screens');
        assert.ok(layout.slice(1).every((row, i) => row.content.top - layout[i].content.bottom <= 9), 'Filter rows have compact vertical spacing');
    }
    await filters.setViewportSize({ width: 1440, height: 1000 });
    await panel.screenshot({ path: path.join(root, '.tmp/product-filters-qa/filters.png') });
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ passed:true, numeric_inputs:3, debounced_updates:3, implicit_saves:0, explicit_save:true, compact_filters:5, widths:[1440,390] }));
} finally {
    await browser.close();
}
