<?php

namespace App\Livewire\Partner;

use App\Exports\PartnerOrderSummaryMatrixExport;
use App\Livewire\Partner\Concerns\RequiresVisiblePartnerSeason;
use App\Models\Brand;
use App\Models\Order;
use App\Models\OrderSheetType;
use App\Models\PartnerUser;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\Season;
use App\Services\Partner\OrderSummaryPriceLists;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

class OrderSummary extends Component
{
    use RequiresVisiblePartnerSeason;

    public Season $season;

    public Brand $brand;

    public OrderSheetType $orderSheetType;

    #[Locked]
    public $orders;

    public string $catalogGroupName = '';

    public array $matrixGroups = [];

    public array $pieceQuantities = [];

    public array $assortmentQuantities = [];

    public array $summaryTotals = [
        'quantity' => 0,
        'wholesale_value' => 0.0,
        'retail_value' => 0.0,
    ];

    public bool $allowAssortmentOrdering = true;

    public bool $showAllCatalogGroups = true;

    #[Locked]
    public ?int $priceListId = null;

    #[Locked]
    public ?int $retailPriceListId = null;

    #[Locked]
    public string $displayCurrencySymbol = '';

    public $selectedDisplayPriceListId = null;

    protected ?array $productPriceCache = null;

    public function mount(
        Season $season,
        Brand $brand,
        OrderSheetType $orderSheetType
    ): void {
        $this->assertPartnerSeasonVisible($season->id);
        $startedAt = microtime(true);
        $checkpoint = $startedAt;

        Log::info('OrderSummary timing: mount started');

        $this->season = $season;
        $this->brand = $brand;
        $this->orderSheetType = $orderSheetType;

        $partnerUser = PartnerUser::find(auth('partner')->id());

        abort_unless($partnerUser?->active, 403);

        $selectedOrderIds = collect(explode(',', (string) request('orders')))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $query = $partnerUser->accessibleOrdersQuery()
            ->where('season_id', $this->season->id)
            ->where('brand_id', $this->brand->id)
            ->where('order_sheet_type_id', $this->orderSheetType->id);

        if ($selectedOrderIds->isNotEmpty()) {
            $query->whereIn('id', $selectedOrderIds);
        }

        $this->orders = $query
            ->with([
                'partnerAddress.language',
                'priceList.currency',
            ])
            ->orderBy('id')->get();

        abort_if(
            $this->orders->isEmpty()
                || ($selectedOrderIds->isNotEmpty()
                    && $this->orders->count() !== $selectedOrderIds->count()),
            403
        );

        Log::info('OrderSummary timing: orders loaded', [
            'seconds' => round(microtime(true) - $checkpoint, 3),
            'orders' => $this->orders->count(),
        ]);

        $checkpoint = microtime(true);

        $this->setPartnerLocale();
        $this->setDisplayPriceContext();
        $this->loadExistingQuantities();

        Log::info('OrderSummary timing: quantities loaded', [
            'seconds' => round(microtime(true) - $checkpoint, 3),
            'piece_skus' => count($this->pieceQuantities),
            'assortment_skus' => count($this->assortmentQuantities),
        ]);

        $checkpoint = microtime(true);

        $this->allowAssortmentOrdering = collect(
            $this->assortmentQuantities
        )->sum() > 0;

        $this->buildMatrixGroups();

        Log::info('OrderSummary timing: matrix groups built', [
            'seconds' => round(microtime(true) - $checkpoint, 3),
            'matrix_groups' => count($this->matrixGroups),
        ]);

        $checkpoint = microtime(true);

        $this->calculateMatrixTotals();

        Log::info('OrderSummary timing: totals calculated', [
            'seconds' => round(microtime(true) - $checkpoint, 3),
        ]);

        Log::info('OrderSummary timing: mount finished', [
            'seconds' => round(microtime(true) - $startedAt, 3),
        ]);
    }

    public function hydrate(): void
    {
        $this->authorizeSummaryOrders();
        try {
            $this->selectedDisplayPriceList();
        } catch (ValidationException) {
            abort(403);
        }
    }

    protected function authorizeSummaryOrders(): void
    {
        $this->assertPartnerSeasonVisible();
        $user = PartnerUser::find(auth('partner')->id());
        abort_unless($user?->active, 403);
        $ids = $this->orders->modelKeys();
        $orders = $user->accessibleOrdersQuery()->whereKey($ids)->where('season_id', $this->season->id)
            ->where('brand_id', $this->brand->id)->where('order_sheet_type_id', $this->orderSheetType->id)
            ->with(['partnerAddress.language', 'priceList.currency'])->orderBy('id')->get();
        abort_if($ids === [] || $orders->count() !== count($ids), 403);
        $this->orders = $orders;
    }

    public function getDisplayPriceListsProperty(): Collection
    {
        $user = PartnerUser::find(auth('partner')->id());
        abort_unless($user?->active, 403);

        return app(OrderSummaryPriceLists::class)->forUser($user)->with('currency')->orderBy('code')->get();
    }

    protected function selectedDisplayPriceList(): ?PriceList
    {
        $id = $this->selectedDisplayPriceListId;
        if ($id === null || $id === '') {
            return null;
        }
        Validator::make(['selectedDisplayPriceListId' => $id], ['selectedDisplayPriceListId' => ['integer', 'min:1']],
            ['selectedDisplayPriceListId.integer' => __('partner.summary_price_list_invalid'),
                'selectedDisplayPriceListId.min' => __('partner.summary_price_list_invalid')])->validate();
        $lists = $this->displayPriceLists;
        $list = $lists->firstWhere('id', (int) $id);
        if ($lists->count() < 2 || ! $list) {
            throw ValidationException::withMessages(['selectedDisplayPriceListId' => __('partner.summary_price_list_invalid')]);
        }

        return $list;
    }

    protected function setDisplayPriceContext(): void
    {
        $list = $this->selectedDisplayPriceList() ?? $this->orders->first()?->priceList;
        $this->priceListId = $list?->id;
        $this->retailPriceListId = $list?->retail_price_list_id;
        $this->displayCurrencySymbol = $list?->currency?->symbol ?? $list?->currency?->code ?? '';
        $this->productPriceCache = null;
    }

    public function updatedSelectedDisplayPriceListId(): void
    {
        $this->authorizeSummaryOrders();
        $previousId = $this->priceListId;
        try {
            $this->setDisplayPriceContext();
        } catch (ValidationException $exception) {
            $this->selectedDisplayPriceListId = $previousId === $this->orders->first()?->price_list_id ? null : $previousId;
            throw $exception;
        }
        $this->resetValidation('selectedDisplayPriceListId');
        $this->loadExistingQuantities();
        $this->buildMatrixGroups();
        $this->calculateMatrixTotals();
    }

    protected function setPartnerLocale(): void
    {
        app()->setLocale((string) session('partner.locale', 'hu'));
    }

    protected function catalogGroupNameColumn(): string
    {
        return 'catalog_group_name_hu';
    }

    protected function commonName(object $model): string
    {
        return (string) ($model->name_hu ?? '');
    }

    protected function loadExistingQuantities(): void
    {
        $this->pieceQuantities = [];
        $this->assortmentQuantities = [];

        $orderIds = $this->orders
            ->modelKeys();

        if ($orderIds === []) {
            return;
        }

        /*
        * Az adatbázis már SKU-nként összesíti a 212 000+
        * rendelési tételt.
        *
        * Így PHP-ba csak néhány ezer összesített sor érkezik,
        * nem több százezer Eloquent objektum.
        */
        $quantityRows = DB::table('order_items')
            ->select([
                'order_items.sku_id',
            ])
            ->selectRaw('SUM(order_items.quantity) AS total_quantity')
            ->selectRaw(
                'CASE
                    WHEN EXISTS (
                        SELECT 1
                        FROM item_assortments
                        WHERE item_assortments.assortment_sku_id = order_items.sku_id
                    )
                    THEN 1
                    ELSE 0
                END AS is_assortment'
            )
            ->whereIn('order_items.order_id', $orderIds)
            ->groupBy('order_items.sku_id')
            ->get();

        foreach ($quantityRows as $row) {
            $skuId = (int) $row->sku_id;
            $quantity = (int) $row->total_quantity;

            if ((int) $row->is_assortment === 1) {
                $this->assortmentQuantities[$skuId] = $quantity;
            } else {
                $this->pieceQuantities[$skuId] = $quantity;
            }
        }
    }

    protected function buildMatrixGroups(): void
    {
        $catalogGroupColumn = $this->catalogGroupNameColumn();

        $products = Product::query()->visibleToPartners()
            ->with([
                'sizeRange.items.size',
                'colors.skus.size',
                'colors.itemAssortments.assortmentSku',
                'colors.itemAssortments.componentSku.size',
            ])
            ->where('season_id', $this->season->id)
            ->where('brand_id', $this->brand->id)
            ->where('order_sheet_type_id', $this->orderSheetType->id)
            ->where('active', true)
            ->whereNotNull($catalogGroupColumn)
            ->where($catalogGroupColumn, '!=', '')
            ->orderBy('catalog_group_sort')
            ->orderBy('catalog_sort')
            ->orderBy('model_code')
            ->get();

        $groups = collect();

        foreach ($products->groupBy(fn (Product $product) => $product->{$catalogGroupColumn} ?: 'EGYEB') as $catalogGroupName => $catalogProducts) {
            foreach ($catalogProducts->groupBy(fn (Product $product) => $product->sizeRange?->matrix_group ?: 'EGYEB') as $matrixGroup => $matrixProducts) {

                $sizes = $matrixProducts
                    ->pluck('sizeRange')
                    ->filter()
                    ->flatMap(fn ($sizeRange) => $sizeRange->items)
                    ->filter(fn ($item) => $item->size)
                    ->map(fn ($item) => [
                        'id' => (int) $item->size->id,
                        'code' => (string) $item->size->code,

                        /*
                         * Elsődlegesen a sizes tábla order mezőjét használjuk.
                         * Ha nálad mégis sort_order a mező neve a sizes táblában,
                         * akkor az alábbi sorban az order maradhat fallback előtt.
                         */
                        'sort_order' => (int) (
                            $item->size->order
                            ?? $item->size->sort_order
                            ?? $item->sort_order
                            ?? 0
                        ),
                    ])
                    ->unique('id')
                    ->sortBy([
                        fn ($a, $b) => ($a['sort_order'] ?? 0) <=> ($b['sort_order'] ?? 0),
                        fn ($a, $b) => strcmp((string) $a['code'], (string) $b['code']),
                    ])
                    ->values()
                    ->all();

                $groups->push([
                    'catalog_group' => $catalogGroupName,
                    'matrix_group' => $this->showAllCatalogGroups
                        ? $catalogGroupName.' / '.$matrixGroup
                        : $matrixGroup,
                    'raw_matrix_group' => $matrixGroup,
                    'sizes' => $sizes,
                    'products' => $matrixProducts
                        ->map(fn (Product $product) => $this->formatProduct($product))
                        ->values()
                        ->all(),
                ]);
            }
        }

        $this->matrixGroups = $groups->values()->all();
    }

    protected function calculateMatrixTotals(): void
    {
        /*
        * A darabos mennyiségekkel indulunk.
        *
        * A kulcs a SKU azonosítója, az érték pedig az összes
        * kiválasztott rendelésben szereplő darabszám.
        */
        $skuTotals = [];

        foreach ($this->pieceQuantities as $skuId => $quantity) {
            $skuTotals[(int) $skuId] = (int) $quantity;
        }

        /*
        * Az assortmentek tartalmát csak egyszer bontjuk szét
        * komponens SKU-kra.
        */
        foreach ($this->matrixGroups as $matrixGroup) {
            foreach ($matrixGroup['products'] as $product) {
                foreach ($product['colors'] as $color) {
                    foreach ($color['assortments'] as $assortment) {
                        $assortmentSkuId =
                            (int) $assortment['sku_id'];

                        $assortmentQuantity = (int) (
                            $this->assortmentQuantities[
                                $assortmentSkuId
                            ] ?? 0
                        );

                        if ($assortmentQuantity === 0) {
                            continue;
                        }

                        foreach (
                            $assortment['content'] as $componentSkuId => $componentQuantity
                        ) {
                            $componentSkuId =
                                (int) $componentSkuId;

                            $componentQuantity =
                                (int) $componentQuantity;

                            $skuTotals[$componentSkuId] = (
                                $skuTotals[$componentSkuId] ?? 0
                            ) + (
                                $assortmentQuantity
                                * $componentQuantity
                            );
                        }
                    }
                }
            }
        }

        $summaryQuantity = 0;
        $summaryWholesaleValue = 0.0;
        $summaryRetailValue = 0.0;

        /*
        * A kész SKU-összesítéseket beírjuk közvetlenül
        * a matrixGroups struktúrába.
        *
        * Így a Blade-ben már nincs számítás.
        */
        foreach ($this->matrixGroups as &$matrixGroup) {
            foreach ($matrixGroup['products'] as &$product) {
                foreach ($product['colors'] as &$color) {
                    $rowTotal = 0;

                    foreach ($color['sku_map'] as &$sku) {
                        $skuId = (int) $sku['id'];

                        $skuTotal = (int) (
                            $skuTotals[$skuId] ?? 0
                        );

                        $sku['total_quantity'] = $skuTotal;

                        $rowTotal += $skuTotal;
                    }

                    unset($sku);

                    $rowWholesaleValue = $rowTotal
                        * (float) ($product['price'] ?? 0);

                    $rowRetailValue = $rowTotal
                        * (float) ($product['retail_price'] ?? 0);

                    $color['row_total'] = $rowTotal;

                    $color['row_wholesale_value'] =
                        $rowWholesaleValue;

                    $color['row_retail_value'] =
                        $rowRetailValue;

                    $summaryQuantity += $rowTotal;

                    $summaryWholesaleValue +=
                        $rowWholesaleValue;

                    $summaryRetailValue +=
                        $rowRetailValue;
                }

                unset($color);
            }

            unset($product);
        }

        unset($matrixGroup);

        $this->summaryTotals = [
            'quantity' => $summaryQuantity,
            'wholesale_value' => $summaryWholesaleValue,
            'retail_value' => $summaryRetailValue,
        ];
    }

    protected function formatProduct(Product $product): array
    {
        $wholesalePrice = $this->getProductPrice($product->id, $this->priceListId);

        $retailPrice = $this->retailPriceListId
            ? $this->getProductPrice($product->id, $this->retailPriceListId)
            : 0;

        return [
            'id' => $product->id,
            'model_code' => $product->model_code,
            'catalog_page' => $product->catalog_page ?? null,
            'name' => $this->commonName($product),
            'price' => $wholesalePrice,
            'retail_price' => $retailPrice,
            'colors' => $product->colors
                ->where('active', true)
                ->sortBy('sort_order')
                ->map(fn ($color) => [
                    'id' => $color->id,
                    'code' => $color->code,
                    'name' => $this->commonName($color),
                    'sku_map' => $color->skus
                        ->where('active', true)
                        ->mapWithKeys(fn ($sku) => [
                            $sku->size_id => [
                                'id' => $sku->id,
                                'code' => $sku->sku_code,
                            ],
                        ])
                        ->all(),
                    'assortments' => $this->formatAssortments($color),
                ])
                ->values()
                ->all(),
        ];
    }

    protected function formatAssortments($color): array
    {
        return $color->itemAssortments
            ->groupBy('assortment_sku_id')
            ->map(function ($items, int $assortmentSkuId) {
                $assortmentSku = $items->first()->assortmentSku;

                return [
                    'sku_id' => $assortmentSkuId,
                    'code' => $assortmentSku?->sku_code,
                    'content' => $items
                        ->mapWithKeys(fn ($item) => [
                            $item->component_sku_id => (int) $item->quantity,
                        ])
                        ->all(),
                    'content_by_size' => $items
                        ->mapWithKeys(fn ($item) => [
                            $item->componentSku?->size_id => (int) $item->quantity,
                        ])
                        ->all(),
                ];
            })
            ->values()
            ->all();
    }

    protected function getProductPrice(int $productId, ?int $priceListId): float
    {
        if (! $priceListId) {
            return 0;
        }

        if ($this->productPriceCache === null) {
            $this->productPriceCache = [];
            foreach (PriceListItem::whereIn('price_list_id', array_filter([$this->priceListId, $this->retailPriceListId]))
                ->where('season_id', $this->season->id)->orderBy('id')->get(['product_id', 'price_list_id', 'net_price']) as $row) {
                $this->productPriceCache[$row->price_list_id.':'.$row->product_id] ??= (float) $row->net_price;
            }
        }

        return $this->productPriceCache[$priceListId.':'.$productId] ?? 0;
    }

    public function getCurrencySymbol(): string
    {
        return $this->displayCurrencySymbol;
    }

    public function exportExcel()
    {
        $this->authorizeSummaryOrders();
        $export = new PartnerOrderSummaryMatrixExport($this->orders, $this->selectedDisplayPriceList());

        return Excel::download(
            $export,
            $export->filename()
        );
    }

    public function render()
    {
        $startedAt = microtime(true);

        $this->setPartnerLocale();

        $view = view('livewire.partner.order-summary')
            ->layout('components.layouts.app');

        Log::info('OrderSummary timing: render prepared', [
            'seconds' => round(microtime(true) - $startedAt, 3),
        ]);

        return $view;
    }
}
