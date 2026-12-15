<div class="space-y-8 pl-4" x-data="{}">
    <style>
        .matrix-scroll::-webkit-scrollbar {
            height: 16px;
        }

        .matrix-scroll::-webkit-scrollbar-track {
            background: #ddd;
        }

        .matrix-scroll::-webkit-scrollbar-thumb {
            background: #888;
            border-radius: 8px;
        }
    </style>

    @if (session('success'))
        <div class="rounded bg-green-100 p-3 text-green-800">
            {{ session('success') }}
        </div>
    @endif

    <div class="flex flex-wrap items-center gap-3 text-sm">
        <a href="{{ route('partner.orders.select', ['tab' => 'summary']) }}" wire:navigate class="rounded border border-slate-300 bg-slate-50 px-3 py-2 font-semibold" data-back-to-orders>{{ __('partner.back_to_orders') }}</a>
        <a href="{{ route('partner.seasons.select') }}" wire:navigate class="rounded border bg-amber-50 px-3 py-2 font-semibold">{{ __('partner.change_season') }}</a>
    </div>

    <div class="mb-4 rounded-lg border bg-white p-4 text-sm shadow-sm">
        <div class="text-xl font-bold">
            {{ __('partner.summary_order_sheet') }}
        </div>
    
        <div class="mt-3 space-y-2 text-sm">
        
            <div>
                <span class="font-semibold">
                    {{ __('partner.partner_code') }}:
                </span>
        
                TOTAL
            </div>
        
            <div>
                <span class="font-semibold">
                    {{ __('partner.partner_name') }}:
                </span>
        
                TOTAL
            </div>
        
            <div>
                <span class="font-semibold">
                    {{ __('partner.season') }}:
                </span>
        
                {{ $season->name }}
            </div>
        
            <div>
                <span class="font-semibold">
                    {{ __('partner.brand') }}:
                </span>
        
                {{ $brand->name }}
            </div>
        
            <div>
                <span class="font-semibold">
                    {{ __('partner.order_sheet_type') }}:
                </span>
        
                {{ $orderSheetType->translate('name') }}
            </div>
        
        </div>

        <div class="mt-2 text-gray-600">
            {{ __('partner.summary_description') }}
        </div>

        @php
            $displayLists = $this->displayPriceLists;
            $defaultList = $orders->first()?->priceList;
            $currentList = $selectedDisplayPriceListId ? $displayLists->firstWhere('id', (int) $selectedDisplayPriceListId) : $defaultList;
        @endphp
        <div class="mt-4 rounded border bg-sky-50 p-3" data-summary-price-list>
            @if ($displayLists->count() > 1)
                <label class="block text-sm font-semibold">
                    {{ __('partner.summary_price_list_label') }}
                    <select wire:model.live="selectedDisplayPriceListId" wire:loading.attr="disabled" wire:target="selectedDisplayPriceListId"
                        class="mt-1 block w-full max-w-xl rounded border border-slate-300 bg-white px-3 py-2 font-normal">
                        <option value="" @selected(! $selectedDisplayPriceListId)>{{ __('partner.summary_price_list_default', ['code' => $defaultList?->code ?? '—']) }}</option>
                        @foreach ($displayLists as $list)
                            <option value="{{ $list->id }}" @selected((int) $selectedDisplayPriceListId === (int) $list->id)>{{ $list->code }} — {{ $list->translate('name') }} ({{ $list->currency?->code }})</option>
                        @endforeach
                    </select>
                </label>
                <p class="mt-2 text-xs text-slate-600">{{ __('partner.summary_price_list_hint') }}</p>
            @endif
            <p class="mt-2 text-sm">{{ __('partner.price_list') }}: <strong>{{ $currentList?->code ?? '—' }} ({{ $currentList?->currency?->code ?? '—' }})</strong></p>
            @error('selectedDisplayPriceListId') <p role="alert" class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
            <p wire:loading wire:target="selectedDisplayPriceListId" role="status" class="mt-2 text-sm">{{ __('partner.loading') }}</p>
        </div>

        <div class="mt-4">
            <button
                type="button"
                wire:click="exportExcel"
                wire:loading.attr="disabled"
                wire:target="exportExcel,selectedDisplayPriceListId"
                class="rounded bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50"
            >
                {{ __('partner.excel_export') }}
            </button>
        </div>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold">
            {{ __('partner.all_catalog_groups') }}
        </h1>

    </div>

    @if ($this->showAllCatalogGroups)
        <div class="rounded-lg border bg-gray-50 p-3">
            <div class="mb-2 text-sm font-semibold text-gray-700">
                {{ __('partner.catalog_group_navigation') }}
            </div>

            <div class="flex flex-wrap gap-2">
                @foreach (collect($matrixGroups)->pluck('catalog_group')->filter()->unique()->values() as $catalogGroup)
                    <a
                        href="#catalog-group-{{ \Illuminate\Support\Str::slug($catalogGroup) }}"
                        class="rounded bg-white px-3 py-1 text-sm text-blue-700 ring-1 ring-gray-200 hover:bg-blue-50"
                    >
                        {{ $catalogGroup }}
                    </a>
                @endforeach
            </div>
        </div>
    @endif

    @php
        $summary = $summaryTotals;
    @endphp

    <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
        <div class="rounded border bg-blue-50 p-4">
            <div class="font-bold mb-2">
                {{ __('partner.total_quantity') }}
            </div>

            <div class="text-2xl font-bold">
                {{ number_format($summary['quantity'], 0, ',', ' ') }}
            </div>
        </div>

        <div class="rounded border bg-green-50 p-4">
            <div class="font-bold mb-2">
                {{ __('partner.wholesale_value') }}
            </div>

            <div class="text-2xl font-bold">
                {{ number_format($summary['wholesale_value'], 2, ',', ' ') }}
                {{ $this->getCurrencySymbol() }}
            </div>
        </div>

        <div class="rounded border bg-yellow-50 p-4">
            <div class="font-bold mb-2">
                {{ __('partner.retail_value') }}
            </div>

            <div class="text-2xl font-bold">
                {{ number_format($summary['retail_value'], 2, ',', ' ') }}
                {{ $this->getCurrencySymbol() }}
            </div>
        </div>
    </div>

    @php
        $printedCatalogGroupAnchors = [];
    @endphp

    @foreach ($matrixGroups as $matrixGroup)
        @php
            $catalogGroupAnchor = $matrixGroup['catalog_group'] ?? $matrixGroup['matrix_group'];

            $shouldPrintCatalogGroupAnchor = $this->showAllCatalogGroups
                && $catalogGroupAnchor
                && ! in_array($catalogGroupAnchor, $printedCatalogGroupAnchors, true);

            if ($shouldPrintCatalogGroupAnchor) {
                $printedCatalogGroupAnchors[] = $catalogGroupAnchor;
            }
        @endphp

        <div
            @if ($shouldPrintCatalogGroupAnchor)
                id="catalog-group-{{ \Illuminate\Support\Str::slug($catalogGroupAnchor) }}"
            @endif
            class="space-y-3 scroll-mt-4"
        >
            <h2 class="text-xl font-semibold">
                {{ $matrixGroup['matrix_group'] }}
            </h2>

            <div
                class="matrix-scroll overflow-x-auto"
                style="scrollbar-width: auto; scrollbar-color: #888 #ddd;"
            >
                <table class="border-collapse border text-sm">
                    <thead>
                        <tr class="bg-gray-100">
                            <th class="sticky left-0 z-30 border border-gray-400 bg-gray-100 p-3 text-center w-20 min-w-20">
                                {{ __('partner.model') }}
                            </th>

                            <th class="sticky left-20 z-30 border border-gray-400 bg-gray-100 p-3 text-center w-24 min-w-24">
                                {{ __('partner.name') }}
                            </th>

                            <th class="sticky left-44 z-30 border border-gray-400 bg-gray-100 p-3 text-center w-24 min-w-24">
                                {{ __('partner.color') }}
                            </th>

                            <th class="border border-gray-400 bg-gray-100 p-3 text-center w-14 min-w-14">
                                {{ __('partner.page') }}
                            </th>

                            <th class="border border-gray-400 bg-gray-100 p-3 text-center w-25 min-w-25">
                                {{ __('partner.wholesale_price') }}
                            </th>

                            <th class="border border-gray-400 bg-gray-100 p-3 text-center w-25 min-w-25">
                                {{ __('partner.retail_price') }}
                            </th>

                            @foreach ($matrixGroup['sizes'] as $size)
                                <th class="border border-gray-400 p-2 text-center w-12 min-w-12">
                                    {{ $size['code'] }}
                                </th>
                            @endforeach

                            @if ($allowAssortmentOrdering)
                                <th class="border border-gray-400 p-2 text-center w-20 min-w-20 bg-yellow-200 font-bold">
                                    {{ __('partner.assortment_order') }}
                                </th>

                                @foreach ($matrixGroup['sizes'] as $size)
                                    <th class="border border-gray-400 p-2 text-center w-12 min-w-12">
                                        {{ $size['code'] }}
                                    </th>
                                @endforeach
                            @endif

                            <th class="border border-gray-400 p-2 text-center w-24 min-w-24 bg-gray-200 font-bold">
                                {{ __('partner.total_quantity') }}
                            </th>

                            <th class="border border-gray-400 p-2 text-center w-28 min-w-28 bg-gray-200 font-bold">
                                {{ __('partner.wholesale_value') }}
                            </th>

                            <th class="border border-gray-400 p-2 text-center w-28 min-w-28 bg-gray-200 font-bold">
                                {{ __('partner.retail_value') }}
                            </th>
                        </tr>
                    </thead>

                    <tbody>
                        @foreach ($matrixGroup['products'] as $product)
                            @foreach ($product['colors'] as $color)
                                <tr>
                                    <td class="sticky left-0 z-20 border border-gray-400 bg-white p-3 font-semibold w-20 min-w-20">
                                        {{ $product['model_code'] }}
                                    </td>

                                    <td class="sticky left-20 z-20 border border-gray-400 bg-white p-3 font-semibold w-24 min-w-24">
                                        <button
                                            type="button"
                                            x-on:click="$dispatch('open-product-images', { productId: {{ (int) $product['id'] }} })"
                                            class="text-blue-700 underline hover:text-blue-900"
                                        >
                                            {{ $product['name'] }}
                                        </button>
                                    </td>

                                    <td class="sticky left-44 z-20 border border-gray-400 bg-white p-3 font-semibold w-24 min-w-24">
                                        {{ $color['name'] }}
                                    </td>

                                    <td class="border border-gray-400 bg-white p-3 text-center w-14 min-w-14">
                                        {{ $product['catalog_page'] ?? '' }}
                                    </td>

                                    <td class="border border-gray-400 bg-white p-3 text-right w-25 min-w-25 whitespace-nowrap">
                                        {{ number_format($product['price'], 2, ',', ' ') }}
                                        {{ $this->getCurrencySymbol() }}
                                    </td>

                                    <td class="border border-gray-400 bg-white p-3 text-right w-25 min-w-25 whitespace-nowrap">
                                        {{ number_format($product['retail_price'], 2, ',', ' ') }}
                                        {{ $this->getCurrencySymbol() }}
                                    </td>

                                    @foreach ($matrixGroup['sizes'] as $size)
                                        @php
                                            $sku = $color['sku_map'][$size['id']] ?? null;
                                        @endphp

                                        <td class="border border-gray-400 bg-gray-50 p-1 text-center w-12 min-w-12">
                                            @if ($sku)
                                                {{ (int) ($pieceQuantities[$sku['id']] ?? 0) }}
                                            @else
                                                <span class="text-gray-400">-</span>
                                            @endif
                                        </td>
                                    @endforeach

                                    @if ($allowAssortmentOrdering)
                                        <td class="border border-gray-400 p-1 text-center w-20 min-w-20 bg-yellow-100">
                                            @foreach ($color['assortments'] as $assortment)
                                                <div class="font-semibold">
                                                    {{ (int) ($assortmentQuantities[$assortment['sku_id']] ?? 0) }}
                                                </div>
                                            @endforeach
                                        </td>

                                        @foreach ($matrixGroup['sizes'] as $size)
                                            @php
                                                $sku = $color['sku_map'][$size['id']] ?? null;
                                            @endphp

                                            <td class="border border-gray-400 bg-gray-50 p-1 text-center w-12 min-w-12">
                                                @if ($sku)
                                                    {{ (int) ($sku['total_quantity'] ?? 0) }}
                                                @else
                                                    <span class="text-gray-400">-</span>
                                                @endif
                                            </td>
                                        @endforeach
                                    @endif
                                    

                                    <td class="border border-gray-400 bg-gray-200 p-1 text-center font-semibold w-24 min-w-24">
                                        {{ (int) ($color['row_total'] ?? 0) }}
                                    </td>

                                    <td class="border border-gray-400 bg-gray-200 p-1 text-right font-semibold w-28 min-w-28 whitespace-nowrap">
                                        {{ number_format(
                                            (float) ($color['row_wholesale_value'] ?? 0),
                                            2,
                                            ',',
                                            ' '
                                        ) }}
                                        {{ $this->getCurrencySymbol() }}
                                    </td>

                                    <td class="border border-gray-400 bg-gray-200 p-1 text-right font-semibold w-28 min-w-28 whitespace-nowrap">
                                        {{ number_format(
                                            (float) ($color['row_retail_value'] ?? 0),
                                            2,
                                            ',',
                                            ' '
                                        ) }}
                                        {{ $this->getCurrencySymbol() }}
                                    </td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endforeach

    <x-partner.product-image-gallery :url-template="route('partner.orders.product-images', ['order' => $orders->first()->id, 'product' => '__PRODUCT__'])" />
    
    <div
        wire:loading.flex
        wire:target="exportExcel"
        class="fixed inset-0 z-[9999] items-center justify-center bg-black/50"
    >
        <div class="rounded-lg bg-white px-8 py-6 shadow-xl">
            <div class="flex items-center gap-4">
                <svg
                    class="h-6 w-6 animate-spin text-blue-600"
                    xmlns="http://www.w3.org/2000/svg"
                    fill="none"
                    viewBox="0 0 24 24"
                >
                    <circle
                        class="opacity-25"
                        cx="12"
                        cy="12"
                        r="10"
                        stroke="currentColor"
                        stroke-width="4"
                    ></circle>
    
                    <path
                        class="opacity-75"
                        fill="currentColor"
                        d="M4 12a8 8 0 018-8v8H4z"
                    ></path>
                </svg>
    
                <div>
                    {{ __('partner.export_in_progress') }}
                </div>
            </div>
        </div>
    </div>    
    
</div>
