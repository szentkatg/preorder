// Real Filament/Livewire input bindings; isolated response replay, no application writes.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = process.cwd();
const html = fs.readFileSync(path.join(root, '.tmp/pricing-search-qa/page.html'), 'utf8');
const browser = await chromium.launch({ executablePath: process.env.PRICING_TEST_BROWSER, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 }, serviceWorkers: 'block' });
    const requests = [];
    const errors = [];
    let markup;
    page.on('pageerror', e => errors.push(e.message));
    await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.hostname !== 'localhost') return route.abort();
        if (url.pathname === '/admin/pricing-parameters') return route.fulfill({ contentType: 'text/html', body: html });
        if (url.pathname === '/livewire/update') {
            const payload = request.postDataJSON();
            requests.push(payload);
            const components = payload.components.map(component => {
                const snapshot = JSON.parse(component.snapshot);
                for (const [key, value] of Object.entries(component.updates)) {
                    const parts = key.split('.');
                    let target = snapshot.data;
                    for (const part of parts.slice(0, -1)) {
                        target = target[part];
                        if (Array.isArray(target) && target[1]?.s === 'arr') target = target[0];
                    }
                    target[parts.at(-1)] = value;
                }
                return { snapshot: JSON.stringify(snapshot), effects: { html: markup, returns: component.calls.map(() => null) } };
            });
            await new Promise(resolve => setTimeout(resolve, 350));
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ components, assets: [] }) });
        }
        const file = url.pathname === '/livewire/livewire.min.js'
            ? path.join(root, 'vendor/livewire/livewire/dist/livewire.min.js')
            : path.resolve(root, 'public', '.' + decodeURIComponent(url.pathname));
        if (!file.startsWith(root + path.sep) || !fs.existsSync(file) || !fs.statSync(file).isFile()) return route.fulfill({ status:404, body:'' });
        return route.fulfill({ contentType: {'.css':'text/css','.js':'application/javascript','.woff2':'font/woff2'}[path.extname(file)] || 'application/octet-stream', body:fs.readFileSync(file) });
    });
    await page.goto('http://localhost/admin/pricing-parameters', { waitUntil: 'networkidle' });
    const input = page.locator('input[wire\\:model="tableColumnSearches.value"]');
    // Replay raw server HTML, not Alpine's expanded x-for clones (which have local scopes).
    markup = await page.evaluate(source => {
        const doc = new DOMParser().parseFromString(source, 'text/html');
        const field = [...doc.querySelectorAll('input')].find(el => el.getAttribute('wire:model') === 'tableColumnSearches.value');
        return field.closest('[wire\\:id]').outerHTML;
    }, html);
    await input.fill('');
    await input.pressSequentially('123456789', { delay: 90 });
    await page.waitForTimeout(800);
    assert.equal(requests.length, 0, 'Typing must not send requests');
    assert.equal(await input.inputValue(), '123456789');
    await input.press('Enter');
    await page.waitForFunction(() => window.Livewire && true);
    await page.waitForTimeout(100);
    assert.equal(requests.length, 1, 'Enter submits once');
    assert.equal(requests[0].components[0].updates['tableColumnSearches.value'], '123456789');
    await input.pressSequentially('0123', { delay: 90 });
    await page.waitForTimeout(500);
    assert.equal(await input.inputValue(), '1234567890123', 'An in-flight response must not erase newly typed characters');
    assert.equal(requests.length, 1);
    await input.blur();
    await page.waitForTimeout(700);
    assert.equal(requests.length, 2, 'Blur submits the latest text');
    assert.equal(requests[1].components[0].updates['tableColumnSearches.value'], '1234567890123');
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ passed:true, typing_requests:0, enter_requests:1, blur_requests:1, delayed_response_preserves_text:true }));
} finally {
    await browser.close();
}
