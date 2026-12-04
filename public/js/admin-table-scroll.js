(() => {
    if (window.__adminTableScrollEnhancer) return;
    window.__adminTableScrollEnhancer = true;

    const tables = new Map();
    const modalPositions = new Map();
    let frame = null;
    let needsRescan = false;
    let livewireHookRegistered = false;
    const resizeObserver = new ResizeObserver(() => scheduleUpdate());

    function setStyle(element, property, value) {
        if (element.style.getPropertyValue(property) !== value) element.style.setProperty(property, value);
    }

    function tableKey(container) {
        const owner = container.closest('[wire\\:id]');
        const siblings = Array.from(document.querySelectorAll('.fi-ta-content-ctn'))
            .filter(candidate => candidate.closest('[wire\\:id]') === owner);
        return JSON.stringify([owner?.getAttribute('wire:id') || window.location?.pathname || 'page', siblings.indexOf(container)]);
    }

    function forgetModal(modal) {
        const state = modalPositions.get(modal);
        if (!state) return;
        state.observer.disconnect();
        window.clearTimeout(state.timer);
        modalPositions.delete(modal);
    }

    function restoreModalPosition(modal, state) {
        if (modalPositions.get(modal) !== state || !state.closing) return;
        for (const point of state.points) {
            // A saved action can replace the content node. Match its Livewire
            // owner/table slot, not a row number or the now-focused element.
            const entry = tables.get(point.container) || Array.from(tables.values()).find(candidate => candidate.key === point.key);
            if (!entry || !entry.container.getClientRects().length) continue;
            entry.container.scrollLeft = point.left;
            entry.container.scrollTop = point.top;
            entry.scrollbar.scrollLeft = entry.container.scrollLeft;
        }
    }

    function closeModal(modal) {
        const state = modalPositions.get(modal);
        if (!state || state.closing) return;
        state.closing = true;
        state.observer.disconnect();
        restoreModalPosition(modal, state);
        // Alpine restores focus asynchronously, and Livewire can morph after
        // the close event. Restore after both, without a permanent scroll lock.
        window.requestAnimationFrame(() => {
            restoreModalPosition(modal, state);
            window.requestAnimationFrame(() => restoreModalPosition(modal, state));
        });
        state.timer = window.setTimeout(() => {
            restoreModalPosition(modal, state);
            if (modalPositions.get(modal) === state) forgetModal(modal);
        }, 350);
    }

    function restoreClosingPositions() {
        for (const [modal, state] of modalPositions) restoreModalPosition(modal, state);
    }

    document.addEventListener('focusin', () => {
        if (modalPositions.size) window.queueMicrotask(restoreClosingPositions);
    });

    document.addEventListener('x-modal-opened', event => {
        const modal = document.getElementById(event.detail?.id);
        if (!modal) return;
        forgetModal(modal);
        const observer = new MutationObserver(() => {
            if (!modal.classList.contains('fi-modal-open')) closeModal(modal);
        });
        modalPositions.set(modal, { observer, closing: false, timer: null,
            points: Array.from(tables.values()).filter(entry => !modal.contains(entry.container) && entry.container.getClientRects().length)
                .map(entry => ({ container: entry.container, key: entry.key, left: entry.container.scrollLeft, top: entry.container.scrollTop })) });
        // Also covers Filament's closeQuietly(), which emits no modal-closed event.
        observer.observe(modal, { attributes: true, attributeFilter: ['class'] });
    });
    window.addEventListener('modal-closed', event => {
        for (const modal of modalPositions.keys()) if (modal.id === event.detail?.id) closeModal(modal);
    });

    function cancelClosingRestores(event) {
        for (const [modal, state] of modalPositions) {
            if (state.closing && !modal.contains(event.target)) forgetModal(modal);
        }
    }
    // Real user navigation wins over the brief focus-restoration settling window.
    for (const name of ['pointerdown', 'wheel', 'touchmove', 'keydown']) {
        document.addEventListener(name, cancelClosingRestores, { capture: true, passive: true });
    }
    document.addEventListener('livewire:navigating', () => {
        for (const modal of modalPositions.keys()) forgetModal(modal);
    });

    function register(container) {
        const host = container.closest('.fi-ta-main') || container.parentElement;
        const scrollbar = document.createElement('div');
        scrollbar.className = 'admin-table-scrollbar';
        scrollbar.setAttribute('wire:ignore', '');
        scrollbar.setAttribute('role', 'region');
        scrollbar.setAttribute('aria-label', 'Táblázat vízszintes görgetése');
        scrollbar.tabIndex = 0;
        const content = document.createElement('div');
        content.className = 'admin-table-scrollbar__content';
        scrollbar.append(content);
        // A real flow item AFTER pagination/filters: it can never cover the last row.
        host.append(scrollbar);
        container.dataset.adminTableScrollEnhanced = 'true';
        const entry = { container, host, scrollbar, content, syncing: false, key: tableKey(container) };
        tables.set(container, entry);

        container.addEventListener('scroll', () => {
            // Native focus scrolling also emits scroll. Correct it before paint,
            // rather than waiting for the end of the modal's close transition.
            restoreClosingPositions();
            if (!entry.syncing) scrollbar.scrollLeft = container.scrollLeft;
        }, { passive: true });
        scrollbar.addEventListener('scroll', () => {
            entry.syncing = true;
            container.scrollLeft = scrollbar.scrollLeft;
            entry.syncing = false;
        }, { passive: true });
        return entry;
    }

    function scanContainers() {
        const containers = Array.from(document.querySelectorAll('.fi-ta-content-ctn'))
            .filter(container => container.querySelector('.fi-ta-table > thead'));
        for (const [container, entry] of tables) {
            if (!containers.includes(container)) {
                entry.scrollbar.remove();
                tables.delete(container);
            }
        }
        resizeObserver.disconnect();
        for (const container of containers) {
            const entry = tables.get(container) || register(container);
            if (pricingPage(entry) && !entry.pricingWheelRegistered) {
                // Only the pricing grid hands the first downward wheel movement
                // to the page, so its introduction scrolls away before its rows.
                container.addEventListener('wheel', event => scrollPricingIntro(entry, event), { passive: false });
                entry.pricingWheelRegistered = true;
            }
            // Morphing may strip client-added attributes without replacing the node.
            container.dataset.adminTableScrollEnhanced = 'true';
            // Livewire may remove the injected node or add pagination after it.
            if (entry.scrollbar.parentElement !== entry.host || entry.host.lastElementChild !== entry.scrollbar) {
                entry.host.append(entry.scrollbar);
            }
            resizeObserver.observe(container);
            resizeObserver.observe(container.querySelector('.fi-ta-table'));
            for (const child of entry.host.children) {
                if (child !== container && child !== entry.scrollbar) resizeObserver.observe(child);
            }
        }
    }

    function viewportBounds(container) {
        let top = 0;
        let bottom = window.visualViewport?.height || window.innerHeight;
        // A relation table can be clipped by a modal's independently scrolling body.
        for (let parent = container.parentElement; parent && parent !== document.body; parent = parent.parentElement) {
            // Do not use the table card's own content-dependent height as a
            // constraint: that would shrink it again on every ResizeObserver tick.
            if (!parent.matches('.fi-modal-content')) continue;
            const rect = parent.getBoundingClientRect();
            top = Math.max(top, rect.top);
            bottom = Math.min(bottom, rect.bottom);
        }
        return { top, bottom };
    }

    function pricingPage(entry) {
        if (entry.container.closest('.fi-modal-content')) return null;
        const page = entry.container.closest('.fi-page');
        return page?.querySelector('[data-pricing-page-scroll]') ? page : null;
    }

    function pricingViewportTop(bounds) {
        const topbar = document.querySelector('.fi-topbar');
        return Math.max(bounds.top, topbar ? topbar.getBoundingClientRect().bottom : 0);
    }

    function scrollPricingIntro(entry, event) {
        if (!pricingPage(entry) || event.cancelable === false || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey
            || event.deltaY <= 0 || Math.abs(event.deltaX) > Math.abs(event.deltaY)
            || event.target?.closest?.('textarea, [contenteditable="true"], [role="listbox"], .fi-dropdown-panel')) return;

        const root = document.scrollingElement;
        if (!root) return;
        const distance = entry.host.getBoundingClientRect().top - pricingViewportTop(viewportBounds(entry.container)) - 8;
        const remaining = root.scrollHeight - root.clientHeight - root.scrollTop;
        if (distance <= 1 || remaining <= 0) return;

        const unit = event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? entry.container.clientHeight : 1;
        const delta = event.deltaY * unit;
        const consumed = Math.min(delta, distance, remaining);
        event.preventDefault();
        root.scrollTop += consumed;
        // Do not discard a large wheel delta that crosses the page/grid boundary.
        if (consumed >= distance - 1 && delta > consumed) entry.container.scrollTop += delta - consumed;
    }

    function updateTable(entry) {
        const { container, scrollbar, content } = entry;
        // Hidden tabs/modals must not contribute zero-width measurements.
        if (!container.getClientRects().length) {
            scrollbar.classList.remove('is-visible');
            return;
        }
        const wide = container.scrollWidth > container.clientWidth + 1;
        scrollbar.classList.toggle('is-visible', wide);

        const rect = container.getBoundingClientRect();
        const bounds = viewportBounds(container);
        const barRect = scrollbar.getBoundingClientRect();
        const footerHeight = Math.max(0, (wide ? barRect.top : entry.host.getBoundingClientRect().bottom) - rect.bottom);
        const barHeight = wide ? barRect.height : 0;
        const headHeight = container.querySelector('thead')?.getBoundingClientRect().height || 0;
        const minimumHeight = Math.max(64, headHeight + 28);
        const pricing = pricingPage(entry);
        const toolbarHeight = Math.max(0, rect.top - entry.host.getBoundingClientRect().top);
        // Pricing pages must be taller than the viewport when they have an intro.
        // Measuring only the space BELOW that intro trapped it permanently above
        // a tiny inner list. A full workspace allows normal outer page scrolling.
        const top = pricing ? pricingViewportTop(bounds) + toolbarHeight + 8 : Math.max(bounds.top, rect.top);
        const maximumHeight = pricing ? Infinity : Math.max(minimumHeight, bounds.bottom - bounds.top - 160);
        const availableHeight = bounds.bottom - top - footerHeight - barHeight - 8;
        setStyle(container, '--admin-table-content-max-height', Math.floor(Math.max(minimumHeight, Math.min(maximumHeight, availableHeight))) + 'px');

        if (wide) {
            // Equal scroll ranges, even with a vertical scrollbar consuming table width.
            setStyle(content, 'width', (scrollbar.clientWidth + Math.max(0, container.scrollWidth - container.clientWidth)) + 'px');
            if (!entry.syncing) scrollbar.scrollLeft = container.scrollLeft;
        }
    }

    function scheduleUpdate(rescan = false) {
        needsRescan ||= rescan;
        if (frame !== null) return;
        frame = window.requestAnimationFrame(() => {
            frame = null;
            if (needsRescan) {
                needsRescan = false;
                scanContainers();
            }
            for (const entry of tables.values()) updateTable(entry);
            for (const [modal, state] of modalPositions) {
                if (modal.isConnected === false) closeModal(modal);
                restoreModalPosition(modal, state);
            }
        });
    }

    function registerLivewireHook() {
        if (!window.Livewire || livewireHookRegistered) return;
        livewireHookRegistered = true;
        window.Livewire.hook('morphed', () => scheduleUpdate(true));
    }

    new MutationObserver(mutations => {
        const changed = mutations.some(mutation => !mutation.target.closest?.('.admin-table-scrollbar')
            && [...mutation.addedNodes, ...mutation.removedNodes].some(node => node.nodeType !== 1 || !node.matches('.admin-table-scrollbar')));
        if (changed) scheduleUpdate(true);
    }).observe(document.body, { childList: true, subtree: true });

    // The bar is in normal flow, so it already moves with its table. Resizing
    // the inner list on outer scrolling makes it grow against the user's wheel
    // movement and delays the native hand-off at the list's top/bottom edge.
    // Recalculate only for actual layout/data/viewport changes, never scrolling.
    window.addEventListener('resize', () => scheduleUpdate(true), { passive: true });
    window.visualViewport?.addEventListener('resize', () => scheduleUpdate(), { passive: true });
    document.addEventListener('livewire:navigated', () => scheduleUpdate(true));
    document.addEventListener('livewire:init', registerLivewireHook);
    registerLivewireHook();

    scanContainers();
    scheduleUpdate();
})();
