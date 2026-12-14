@props(['urlTemplate'])

<div
    data-product-image-gallery
    wire:ignore
    wire:key="product-image-gallery-{{ sha1($urlTemplate.'|'.app()->getLocale()) }}"
    x-data="{
        isOpen: false, loading: false, error: false, title: '', groups: [],
        controller: null, requestNumber: 0, lastFocused: null,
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
    <template x-teleport="body">
        <div x-show="isOpen" style="display: none" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4 sm:p-6" x-on:click.self="close()">
            <section x-ref="dialog" role="dialog" aria-modal="true" aria-label="{{ __('partner.product_images') }}"
                x-on:keydown.tab="trapFocus($event)" class="max-h-[90vh] w-full max-w-5xl overflow-y-auto rounded bg-white p-4 shadow-xl sm:p-6" :aria-busy="loading">
                <header class="mb-4 flex items-center justify-between gap-4">
                    <h2 class="text-xl font-bold" x-text="title || {{ \Illuminate\Support\Js::from(__('partner.product_images')) }}"></h2>
                    <button x-ref="closeButton" type="button" x-on:click="close()" aria-label="{{ __('partner.close') }}" class="rounded bg-gray-200 px-3 py-1 text-sm hover:bg-gray-300">×</button>
                </header>
                <div x-show="loading" role="status" class="rounded bg-gray-100 p-4">{{ __('partner.loading') }}</div>
                <div x-show="error" role="alert" class="rounded bg-red-50 p-4 text-red-700">{{ __('partner.image_gallery_load_failed') }}</div>
                <div x-show="!loading && !error && !groups.length" class="rounded bg-gray-100 p-4 text-gray-700">{{ __('partner.no_images_uploaded') }}</div>
                <div x-show="!loading && !error" class="space-y-6">
                    <template x-for="group in groups" :key="group.key">
                        <section>
                            <h3 class="mb-2 font-semibold" x-text="group.title"></h3>
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4">
                                <template x-for="(image, index) in group.images" :key="index">
                                    <a :href="image.url" target="_blank" rel="noopener noreferrer" class="rounded border p-3">
                                        <img :src="image.url" :alt="group.title" loading="lazy" class="w-full cursor-zoom-in object-contain hover:opacity-90" :class="group.type === 'catalog' ? 'h-96' : 'h-56'">
                                    </a>
                                </template>
                            </div>
                        </section>
                    </template>
                </div>
            </section>
        </div>
    </template>
</div>
