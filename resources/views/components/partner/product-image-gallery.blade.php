@props(['urlTemplate'])

<div
    data-product-image-gallery
    wire:ignore
    wire:key="product-image-gallery-{{ sha1($urlTemplate.'|'.app()->getLocale()) }}"
    x-data="{
        isOpen: false, loading: false, error: false, title: '', groups: [],
        controller: null, requestNumber: 0, lastFocused: null,
        get catalogGroups() { return this.groups.filter(group => group.type === 'catalog'); },
        get photoGroups() { return this.groups.filter(group => group.type !== 'catalog'); },
        get photoRows() { return Math.min(this.photoGroups.length, this.photoGroups.length > 4 ? 3 : 2) || 1; },
        get photoColumns() { return Math.ceil(this.photoGroups.length / this.photoRows) || 1; },
        async open(productId) {
            this.controller?.abort();
            const request = ++this.requestNumber;
            if (!this.isOpen) this.lastFocused = document.activeElement;
            this.isOpen = true;
            this.loading = true;
            this.error = false;
            this.title = '';
            this.groups = [];
            this.$nextTick(() => this.$refs.closeButton?.focus());
            const controller = new AbortController();
            this.controller = controller;
            try {
                const url = {{ \Illuminate\Support\Js::from($urlTemplate) }}.replace('__PRODUCT__', String(productId));
                const response = await fetch(url, {
                    headers: { Accept: 'application/json' }, credentials: 'same-origin',
                    redirect: 'error', signal: controller.signal
                });
                if (!response.ok) throw new Error('Image list unavailable');
                const data = await response.json();
                if (request !== this.requestNumber) return;
                this.title = data.title;
                this.groups = data.groups;
            } catch (error) {
                if (error.name !== 'AbortError' && request === this.requestNumber) this.error = true;
            } finally {
                if (request === this.requestNumber) this.loading = false;
            }
        },
        close() {
            ++this.requestNumber;
            this.controller?.abort();
            this.controller = null;
            this.isOpen = false;
            this.loading = false;
            this.groups = [];
            this.lastFocused?.focus();
        },
        trapFocus(event) {
            const nodes = [...this.$refs.dialog.querySelectorAll('button, a[href]')].filter(el => el.offsetParent !== null);
            const first = nodes[0], last = nodes[nodes.length - 1];
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        },
        destroy() { this.controller?.abort(); }
    }"
    x-on:open-product-images.window="open($event.detail.productId)"
    x-on:keydown.escape.window="if (isOpen) { $event.preventDefault(); close(); }"
>
    <style>
        .partner-gallery-dialog { width: min(96vw, 1600px); height: min(92vh, 950px); display: flex; flex-direction: column; overflow: hidden; }
        .partner-gallery-layout { display: grid; grid-template-columns: minmax(0, .9fr) minmax(0, 1.3fr); gap: 1.25rem; flex: 1; min-height: 0; }
        .partner-gallery-layout.without-catalog { grid-template-columns: minmax(0, 1fr); }
        .partner-gallery-catalog { display: flex; flex-direction: column; gap: .5rem; min-height: 0; min-width: 0; }
        .partner-gallery-catalog a { display: block; flex: 1; min-height: 0; }
        .partner-gallery-catalog img { width: 100%; height: 100%; object-fit: contain; }
        .partner-gallery-colors { display: grid; grid-template-columns: repeat(var(--photo-columns), minmax(150px, 1fr)); grid-template-rows: repeat(var(--photo-rows), minmax(0, 1fr)); gap: .75rem; min-width: 0; min-height: 0; overflow: auto; }
        .partner-gallery-color { display: flex; flex-direction: column; min-width: 0; min-height: 0; padding: .5rem; border: 1px solid #e5e7eb; border-radius: .25rem; }
        .partner-gallery-color h3 { margin-bottom: .35rem; flex-shrink: 0; }
        .partner-gallery-color-images { display: flex; gap: .35rem; flex: 1; min-height: 0; overflow-x: auto; }
        .partner-gallery-color-images a { display: block; flex: 1 1 0; min-width: 60px; min-height: 0; }
        .partner-gallery-color-images img { width: 100%; height: 100%; object-fit: contain; }
        @media (max-width: 899px) {
            .partner-gallery-layout { display: flex; flex-direction: column; overflow-y: auto; }
            .partner-gallery-catalog { height: min(60vh, 600px); flex-shrink: 0; }
            .partner-gallery-colors { display: grid; grid-template-columns: minmax(0, 1fr); grid-template-rows: none; grid-auto-rows: 220px; overflow: visible; flex-shrink: 0; }
        }
    </style>
    <template x-teleport="body">
        <div x-show="isOpen" style="display: none" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4 sm:p-6" x-on:click.self="close()">
            <section x-ref="dialog" role="dialog" aria-modal="true" aria-label="{{ __('partner.product_images') }}"
                x-on:keydown.tab="trapFocus($event)" class="partner-gallery-dialog rounded bg-white p-4 shadow-xl sm:p-6" :aria-busy="loading">
                <header class="mb-4 flex shrink-0 items-center justify-between gap-4">
                    <h2 class="text-xl font-bold" x-text="title || {{ \Illuminate\Support\Js::from(__('partner.product_images')) }}"></h2>
                    <button x-ref="closeButton" type="button" x-on:click="close()" aria-label="{{ __('partner.close') }}" class="rounded bg-gray-200 px-3 py-1 text-sm hover:bg-gray-300">×</button>
                </header>
                <div x-show="loading" role="status" class="rounded bg-gray-100 p-4">{{ __('partner.loading') }}</div>
                <div x-show="error" role="alert" class="rounded bg-red-50 p-4 text-red-700">{{ __('partner.image_gallery_load_failed') }}</div>
                <div x-show="!loading && !error && !groups.length" class="rounded bg-gray-100 p-4 text-gray-700">{{ __('partner.no_images_uploaded') }}</div>
                <div x-show="!loading && !error && groups.length" class="partner-gallery-layout" :class="{ 'without-catalog': !catalogGroups.length }">
                    <template x-for="group in catalogGroups" :key="group.key">
                        <section class="partner-gallery-catalog" data-gallery-catalog>
                            <h3 class="font-semibold" x-text="group.title"></h3>
                            <template x-for="(image, index) in group.images" :key="index">
                                <a :href="image.url" target="_blank" rel="noopener noreferrer">
                                    <img :src="image.url" :alt="group.title" class="cursor-zoom-in hover:opacity-90">
                                </a>
                            </template>
                        </section>
                    </template>
                    <div class="partner-gallery-colors" data-gallery-colors :style="{ '--photo-rows': photoRows, '--photo-columns': photoColumns }">
                        <template x-for="group in photoGroups" :key="group.key">
                            <section class="partner-gallery-color" data-gallery-color>
                                <h3 class="font-semibold" x-text="group.title"></h3>
                                <div class="partner-gallery-color-images">
                                    <template x-for="(image, index) in group.images" :key="index">
                                        <a :href="image.url" target="_blank" rel="noopener noreferrer">
                                            <img :src="image.url" :alt="group.title" loading="lazy" class="cursor-zoom-in hover:opacity-90">
                                        </a>
                                    </template>
                                </div>
                            </section>
                        </template>
                    </div>
                </div>
            </section>
        </div>
    </template>
</div>
