<style>
    [data-pricing-resizable-columns] th[data-pricing-average-total]::before { display:none !important; }
    .pricing-average-badges { display:flex; flex-direction:column; align-items:flex-end; gap:2px; margin-bottom:3px; }
    .pricing-average-badge { display:block; max-width:100%; padding:1px 5px; border:1px solid; border-radius:5px; font-size:12px; font-weight:700; font-variant-numeric:tabular-nums; line-height:17px; overflow-wrap:anywhere; }
    .pricing-average-total { color:#1e40af; background:#eff6ff; border-color:#93c5fd; }
    .pricing-average-filtered { color:#166534; background:#f0fdf4; border-color:#86efac; }
    .pricing-average-selected { color:#6b21a8; background:#faf5ff; border-color:#d8b4fe; }
    .dark .pricing-average-total { color:#bfdbfe; background:#1e3a8a66; border-color:#3b82f6; }
    .dark .pricing-average-filtered { color:#bbf7d0; background:#14532d66; border-color:#22c55e; }
    .dark .pricing-average-selected { color:#e9d5ff; background:#581c8766; border-color:#a855f7; }
</style>
<script>
(() => {
    if (window.__pricingMultiplierAverages) { window.__pricingMultiplierAverages(); return; }
    const states = new WeakMap();
    let hooksRegistered = false;
    function renderBadges(root = document) {
        for (const header of root.querySelectorAll('th[data-pricing-average-total]')) {
            let badges = header.querySelector('.pricing-average-badges');
            if (!badges) {
                badges = document.createElement('span');
                badges.className = 'pricing-average-badges';
                header.prepend(badges);
                for (const scope of ['total', 'filtered', 'selected']) {
                    const badge = document.createElement('span');
                    badge.className = 'pricing-average-badge pricing-average-' + scope;
                    badges.append(badge);
                }
            }
            for (const scope of ['total', 'filtered', 'selected']) {
                const badge = badges.querySelector('.pricing-average-' + scope);
                const text = header.getAttribute('data-pricing-average-' + scope) || '';
                if (badge.textContent !== text) badge.textContent = text;
            }
        }
    }
    function applyHeaders(result, root) {
        for (const [name, attributes] of Object.entries(result.headers || {})) {
            const header = [...root.querySelectorAll('th[data-pricing-column]')]
                .find(item => item.dataset.pricingColumn === name);
            if (header) for (const [key, value] of Object.entries(attributes)) header.setAttribute(key, value);
        }
        renderBadges(root);
    }
    function fingerprint(wire, grid) {
        return JSON.stringify([grid.dataset.pricingStorageKey, grid.dataset.pricingFitQuery,
            ...['pricingProjectId', 'tableFilters', 'tableSearch', 'tableColumnSearches'].map(name => wire.get(name))]);
    }
    window.addEventListener('pricing-average-selection', event => {
        const target = event.target;
        const selection = event.detail;
        // The event is dispatched inside an Alpine x-effect. Reading $wire
        // synchronously here would subscribe that selection-only effect to
        // persisted search fields, making every draft keystroke send a POST.
        queueMicrotask(() => syncSelection(target, selection));
    });
    function syncSelection(target, selection) {
        const grid = target.closest('[data-pricing-resizable-columns]');
        const root = grid?.closest('[wire\\:id]');
        if (!root?.isConnected || !grid.querySelector('th[data-pricing-average-total]')) return;
        const wire = window.Livewire?.find(root.getAttribute('wire:id'));
        if (!wire) return;
        const state = states.get(grid) || { version:0, last:null, timer:null };
        states.set(grid, state);
        const context = fingerprint(wire, grid);
        const key = JSON.stringify([context, selection]);
        if (state.last === key) return;
        const initialEmpty = state.last === null && !selection.all && !selection.selected.length && !selection.deselected.length;
        state.last = key;
        state.version++;
        clearTimeout(state.timer);
        if (initialEmpty) return;
        const version = state.version;
        state.timer = setTimeout(async () => {
            try {
                const result = await wire.call('syncPricingAverageSelection', selection.selected, selection.deselected, selection.all);
                if (grid.isConnected && state.version === version && fingerprint(wire, grid) === context) applyHeaders(result, root);
            } catch (error) {
                if (state.version === version) {
                    state.last = null; // Permit retry on the next selection change.
                    for (const header of grid.querySelectorAll('th[data-pricing-average-selected]')) header.setAttribute('data-pricing-average-selected', 'Kijelölt: hiba');
                    renderBadges(grid);
                }
            }
        }, 150);
    }
    function initialise() {
        renderBadges();
        if (!hooksRegistered && window.Livewire?.hook) {
            window.Livewire.hook('morph.updated', () => queueMicrotask(initialise));
            hooksRegistered = true;
        }
        for (const grid of document.querySelectorAll('[data-pricing-resizable-columns]')) {
            if (!grid.querySelector('th[data-pricing-average-total]')) continue;
            const table = grid.querySelector('.fi-ta');
            if (!table || table.querySelector('[data-pricing-selection-watch]')) continue;
            const probe = document.createElement('span');
            probe.hidden = true;
            probe.dataset.pricingSelectionWatch = 'true';
            probe.setAttribute('x-effect', "$dispatch('pricing-average-selection', { selected: Array.from(selectedRecords), deselected: Array.from(deselectedRecords), all: isTrackingDeselectedRecords })");
            table.append(probe);
            window.Alpine?.initTree(probe);
        }
    }
    window.addEventListener('pricing-grid-refreshed', event => {
        const root = document.querySelector('[wire\\:id="' + CSS.escape(event.detail.componentId) + '"]');
        if (root) applyHeaders(event.detail, root);
    });
    window.__pricingMultiplierAverages = initialise;
    for (const name of ['DOMContentLoaded', 'livewire:initialized', 'livewire:navigated']) document.addEventListener(name, initialise);
    initialise();
})();
</script>
