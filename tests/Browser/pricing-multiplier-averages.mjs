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
    let posts = 0;
    const requests = [];
    function updatedValue(property) {
        for (const [key, value] of Object.entries(requests.at(-1).components[0].updates)) {
            if (key === property) return value;
            if (property.startsWith(key + '.')) return property.slice(key.length + 1).split('.').reduce((result, part) => result?.[part], value);
        }
    }
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.hostname !== 'localhost') return route.abort();
        if (url.pathname === '/admin/pricing-huf-retail-calculations') return route.fulfill({ contentType: 'text/html', body: html });
        if (url.pathname === '/livewire/update') {
            posts++;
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
    await page.waitForTimeout(2000);
    assert.equal(posts, 0, 'An idle page must not poll for averages');
    const groupSearch = page.locator('input[wire\\:model="tableColumnSearches.product.itemMainGroup.code"]');
    const beforeTyping = posts;
    await groupSearch.fill('');
    await groupSearch.pressSequentially('T16', { delay:250 });
    await page.waitForTimeout(600);
    assert.equal(posts, beforeTyping, 'Typing a main-group code must not trigger average synchronization or any POST');
    assert.equal(await groupSearch.inputValue(), 'T16');
    await groupSearch.press('Enter');
    await page.waitForTimeout(500);
    assert.equal(posts, beforeTyping + 1, 'Enter must submit exactly once');
    assert.equal(updatedValue('tableColumnSearches.product.itemMainGroup.code'), 'T16');
    assert.deepEqual(requests.at(-1).components[0].calls, []);
    await groupSearch.fill('');
    await page.waitForTimeout(500);
    assert.equal(posts, beforeTyping + 1, 'Clearing a previously submitted search must remain deferred');
    await groupSearch.blur();
    await page.waitForTimeout(500);
    assert.equal(posts, beforeTyping + 2, 'Blur must submit exactly once');
    assert.equal(updatedValue('tableColumnSearches.product.itemMainGroup.code'), '');
    assert.deepEqual(requests.at(-1).components[0].calls, []);
    const rows = page.locator('input.fi-ta-record-checkbox');
    assert.equal(await rows.count(), 2);
    const firstId = await rows.first().getAttribute('value');
    const firstAverage = (inputs[firstId].price / inputs[firstId].base).toFixed(2).replace('.', ',');
    await rows.first().click();
    await page.waitForFunction(value => document.querySelector('.pricing-average-selected')?.textContent === value, 'Kijelölt: ' + firstAverage);
    const beforeSelectedTyping = posts;
    await groupSearch.pressSequentially('B03', { delay:250 });
    await page.waitForTimeout(600);
    assert.equal(posts, beforeSelectedTyping, 'Typing with selected rows must not send a POST either');
    await groupSearch.fill('');
    await groupSearch.blur();
    await page.waitForTimeout(500);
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
    const beforeIdle = posts;
    await page.waitForTimeout(2000);
    assert.equal(posts, beforeIdle, 'Averages must stop updating after a completed selection change');
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ passed:true, updates, posts, typing_posts:0, selected_typing_posts:0, enter_posts:1, blur_posts:1, errors }));
} finally {
    await browser.close();
}
