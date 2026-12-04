// Real Edge regression fixture with the production scroll enhancer. No live database.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PREORDER_PLAYWRIGHT_MODULE || 'playwright');
const root = fileURLToPath(new URL('../..', import.meta.url));
const baselineRef = process.argv.find(argument => argument.startsWith('--baseline='))?.slice('--baseline='.length);
const baseline = Boolean(baselineRef);
if (baseline) assert.match(baselineRef, /^[a-f0-9]{7,40}$/, 'Baseline must identify an existing Git commit');
const browser = await chromium.launch({ channel: 'msedge', headless: true });
const errors = [];
const results = [];
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(blockEnhancer => {
        if (blockEnhancer) window.__adminTableScrollEnhancer = true;
        window.__testHooks = {};
        window.Livewire = { hook(name, callback) { window.__testHooks[name] = callback; } };
    }, baseline);
    await page.goto(new URL('./admin-table-scroll-fixture.html', import.meta.url).href);
    if (baseline) {
        await page.evaluate(() => { window.__adminTableScrollEnhancer = false; });
        await page.addScriptTag({ content: execFileSync('git', ['show', `${baselineRef}:public/js/admin-table-scroll.js`], { cwd: root, encoding: 'utf8' }) });
    }
    await page.waitForSelector('.admin-table-scrollbar.is-visible');
    await page.evaluate(() => {
        const modal = document.createElement('div');
        modal.id = 'previous-season-pairing';
        modal.className = 'fi-modal';
        modal.style.cssText = 'display:none;position:fixed;inset:100px 20%;background:white;z-index:100;padding:25px';
        modal.innerHTML = '<div class="fi-modal-content"><h2>Előző szezon párosítása</h2><label>Üzemmód <select id="mode"><option>Kézi párosítás</option><option>Automatikus</option></select></label><p><input placeholder="Termék keresése"><button id="save">Mentés</button><button id="cancel">Mégsem</button></p></div>';
        document.body.append(modal);
        window.getGrid = () => document.querySelector('.fi-ta-content-ctn');
        window.metrics = () => ({ left: getGrid().scrollLeft, top: getGrid().scrollTop,
            bar: document.querySelector('.admin-table-scrollbar').scrollLeft });
        window.setPosition = async (left, top = 180) => {
            getGrid().scrollLeft = left;
            getGrid().scrollTop = top;
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            return metrics();
        };
        window.openPairing = () => {
            const cell = getGrid().querySelector('tbody tr:nth-child(9) td:last-child');
            cell.innerHTML = '<button data-test-operation>Előző szezon párosítása</button>';
            cell.querySelector('button').focus({ preventScroll: true });
            modal.style.display = 'block';
            modal.classList.add('fi-modal-open');
            document.dispatchEvent(new CustomEvent('x-modal-opened', { bubbles: true, detail: { id: modal.id } }));
            modal.querySelector('select').focus();
        };
        window.closePairing = ({ redraw = false, quiet = false } = {}) => {
            if (redraw) {
                getGrid().replaceWith(getGrid().cloneNode(true));
                window.__testHooks.morphed?.();
            }
            modal.classList.remove('fi-modal-open');
            modal.style.display = 'none';
            if (!quiet) modal.dispatchEvent(new CustomEvent('modal-closed', { bubbles: true, detail: { id: modal.id } }));
            // Same native focus behaviour as Alpine's delayed return to the row
            // action, including a target near the far right of a wide table.
            window.focusTimer = setTimeout(() => {
                getGrid().querySelector('[data-test-operation]').focus();
                window.afterNativeFocus = metrics();
            }, 15);
        };
    });

    for (const [name, options, left] of [
        ['pairing cancel', {}, 420],
        ['pairing save with Livewire content replacement', { redraw: true }, 650],
        ['quiet close / Escape', { quiet: true }, 200],
        ['left edge', {}, 0],
    ]) {
        const before = await page.evaluate(value => setPosition(value), left);
        await page.evaluate(() => openPairing());
        await page.evaluate(value => closePairing(value), options);
        await page.waitForTimeout(70);
        assert.equal((await page.evaluate(() => metrics())).left, before.left,
            `${name}: focus must not leave the table scrolled away until the animation ends`);
        await page.waitForTimeout(430);
        const after = await page.evaluate(() => ({ ...metrics(), native: window.afterNativeFocus }));
        results.push({ name, before, after });
        assert.equal(after.left, before.left, `${name}: horizontal position must survive modal focus restoration`);
        assert.equal(after.top, before.top, `${name}: the original row must remain in view`);
        assert.equal(after.bar, after.left, `${name}: the separate scrollbar must stay synchronized`);
        assert.equal(await page.locator('.admin-table-scrollbar').count(), 1);
    }

    // A nested action preserves its parent modal's table as well as the page
    // table. User input in that still-open parent must cancel the child restore.
    await page.evaluate(() => {
        const outer = document.getElementById('previous-season-pairing');
        const host = document.querySelector('.fi-ta-main').cloneNode(true);
        host.querySelector('.admin-table-scrollbar').remove();
        outer.querySelector('.fi-modal-content').append(host);
        window.__testHooks.morphed?.();
        openPairing();
    });
    await page.waitForSelector('#previous-season-pairing .admin-table-scrollbar.is-visible');
    await page.evaluate(() => {
        const outer = document.getElementById('previous-season-pairing');
        const nestedGrid = outer.querySelector('.fi-ta-content-ctn');
        nestedGrid.scrollLeft = 310;
        nestedGrid.scrollTop = 90;
        const child = document.createElement('div');
        child.id = 'nested-action'; child.className = 'fi-modal fi-modal-open';
        document.body.append(child);
        document.dispatchEvent(new CustomEvent('x-modal-opened', { bubbles: true, detail: { id: child.id } }));
        child.classList.remove('fi-modal-open');
        child.dispatchEvent(new CustomEvent('modal-closed', { bubbles: true, detail: { id: child.id } }));
        nestedGrid.scrollLeft = nestedGrid.scrollWidth;
    });
    await page.waitForTimeout(70);
    assert.equal(await page.locator('#previous-season-pairing .fi-ta-content-ctn').evaluate(el => el.scrollLeft), 310);
    await page.evaluate(() => {
        const nestedGrid = document.querySelector('#previous-season-pairing .fi-ta-content-ctn');
        nestedGrid.dispatchEvent(new WheelEvent('wheel', { bubbles: true }));
        nestedGrid.scrollLeft = 460;
    });
    await page.waitForTimeout(430);
    assert.equal(await page.locator('#previous-season-pairing .fi-ta-content-ctn').evaluate(el => el.scrollLeft), 460);
    await page.evaluate(() => {
        closePairing();
        document.getElementById('nested-action').remove();
        document.querySelector('#previous-season-pairing .fi-ta-main').remove();
        window.__testHooks.morphed?.();
    });
    await page.waitForTimeout(430);

    await page.evaluate(() => setPosition(430));
    await page.evaluate(() => { openPairing(); closePairing(); });
    await page.waitForTimeout(60);
    await page.evaluate(() => {
        document.dispatchEvent(new WheelEvent('wheel', { bubbles: true }));
        getGrid().scrollLeft = 710;
    });
    await page.waitForTimeout(430);
    assert.equal((await page.evaluate(() => metrics())).left, 710, 'New user scrolling must cancel any pending restoration');

    await page.evaluate(() => {
        openPairing(); closePairing();
        document.dispatchEvent(new Event('livewire:navigating'));
        clearTimeout(window.focusTimer);
        getGrid().scrollLeft = 500;
    });
    await page.waitForTimeout(60);
    await page.evaluate(() => { getGrid().scrollLeft = 820; });
    await page.waitForTimeout(430);
    assert.equal((await page.evaluate(() => metrics())).left, 820, 'Navigation must discard old modal snapshots');
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ status: 'passed', engine: 'Microsoft Edge headless', baseline, cases: results,
        userScrollWins: true, nestedModalPositions: true, navigationClearsPositions: true,
        scope: 'Real browser fixture, including pairing fields and asynchronous native focus; not an authenticated application test' }));
} finally {
    await browser.close();
}
