// Isolated browser QA: real generated page/Alpine, mocked renderless responses.
// First capture with PRICING_AVERAGE_CAPTURE=1 and the average_header_fixture test.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const fixture = path.join(root, '.tmp/pricing-average-qa');
const html = fs.readFileSync(path.join(fixture, 'workbench.html'), 'utf8');
const inputs = JSON.parse(fs.readFileSync(path.join(fixture, 'inputs.json'), 'utf8'));
const browser = await chromium.launch({ executablePath: process.env.PRICING_TEST_BROWSER, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, colorScheme: 'dark', serviceWorkers: 'block' });
    const errors = [];
    let updates = 0;
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.hostname !== 'localhost') return route.abort();
        if (url.pathname === '/admin/pricing-huf-retail-calculations') return route.fulfill({ contentType: 'text/html', body: html });
        if (url.pathname === '/livewire/update') {
            const payload = request.postDataJSON();
            const components = payload.components.map(component => {
                const snapshot = JSON.parse(component.snapshot);
                const returns = [];
                for (const call of component.calls || []) {
                    assert.equal(call.method, 'syncPricingAverageSelection');
                    updates++;
                    const [selected, deselected, all] = call.params;
                    const rows = Object.entries(inputs).filter(([id]) => all ? !deselected.map(String).includes(id) : selected.map(String).includes(id));
                    const sum = key => rows.reduce((total, [, row]) => total + row[key], 0);
                    const average = rows.length ? (sum('price') / sum('base')).toFixed(2).replace('.', ',') : '-';
                    returns.push({ componentId: snapshot.memo.id, headers: { multiplier: {
                        'data-pricing-average-multiplier': 'Átlag: 3,50', 'data-pricing-average-total': 'Teljes: 3,50',
                        'data-pricing-average-filtered': 'Szűrt: 3,50', 'data-pricing-average-selected': 'Kijelölt: ' + average,
                    } } });
                    snapshot.data.pricingAverageSelectedIds = [selected, { s:'arr' }];
                    snapshot.data.pricingAverageDeselectedIds = [deselected, { s:'arr' }];
                    snapshot.data.pricingAverageSelectAll = all;
                }
                return { snapshot: JSON.stringify(snapshot), effects: { returns } };
            });
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ components, assets: [] }) });
        }
        const pathname = decodeURIComponent(url.pathname).replaceAll('\\', '/');
        const file = pathname === '/livewire/livewire.min.js' ? path.join(root, 'vendor/livewire/livewire/dist/livewire.min.js') : path.join(root, 'public', pathname);
        if (!file.startsWith(root + path.sep) || !fs.existsSync(file) || !fs.statSync(file).isFile()) return route.fulfill({ status:404, body:'' });
        const type = { '.js':'application/javascript', '.css':'text/css', '.woff2':'font/woff2' }[path.extname(file)] || 'application/octet-stream';
        return route.fulfill({ contentType:type, body:fs.readFileSync(file) });
    });
    await page.goto('http://localhost/admin/pricing-huf-retail-calculations', { waitUntil:'networkidle' });
    const header = page.locator('th[data-pricing-column="multiplier"]');
    await header.locator('.pricing-average-badges').waitFor();
    assert.equal(await header.locator('.pricing-average-total').textContent(), 'Teljes: 3,50');
    assert.equal(await header.locator('.pricing-average-filtered').textContent(), 'Szűrt: 3,50');
    const rows = page.locator('input.fi-ta-record-checkbox');
    assert.equal(await rows.count(), 2);
    const firstId = await rows.first().getAttribute('value');
    const firstAverage = (inputs[firstId].price / inputs[firstId].base).toFixed(2).replace('.', ',');
    await rows.first().click();
    await page.waitForFunction(value => document.querySelector('.pricing-average-selected')?.textContent === value, 'Kijelölt: ' + firstAverage);
    await rows.nth(1).click();
    await page.waitForFunction(() => document.querySelector('.pricing-average-selected')?.textContent === 'Kijelölt: 3,50');
    await page.screenshot({ path:path.join(fixture, 'averages-dark.png') });
    await page.locator('.fi-ta').evaluate(element => window.Alpine.$data(element).deselectAllRecords());
    await page.waitForFunction(() => document.querySelector('.pricing-average-selected')?.textContent === 'Kijelölt: -');
    const allOnPage = page.locator('thead input[type="checkbox"]').first();
    await allOnPage.click();
    await page.waitForFunction(() => document.querySelector('.pricing-average-selected')?.textContent === 'Kijelölt: 3,50');
    await allOnPage.click();
    await page.waitForFunction(() => document.querySelector('.pricing-average-selected')?.textContent === 'Kijelölt: -');
    assert.ok(updates >= 5);
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ passed:true, updates, errors }));
} finally {
    await browser.close();
}
