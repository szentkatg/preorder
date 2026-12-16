<?php

namespace App\Livewire\Partner;

use App\Exports\SalesRepSummaryExport;
use App\Livewire\Partner\Concerns\RequiresSelectedPartnerSeason;
use App\Models\Order;
use App\Models\Partner;
use App\Models\PartnerUser;
use App\Services\LanguageResolver;
use App\Services\Partner\ErpOrderApiAuthorization;
use App\Services\Partner\ErpOrderExportService;
use App\Services\Partner\OrderSubmissionService;
use App\Services\Partner\OrderSummaryCacheVersion;
use App\Services\Partner\PartnerSeasonContext;
use App\Services\Partner\SalesRepOrderSummaryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

class SalesRepOrderSummary extends Component
{
    use RequiresSelectedPartnerSeason;

    protected ?Collection $accessibleOrdersCache = null;

    protected ?Collection $salesRepOrderSummariesCache = null;

    protected ?Collection $filteredSummariesCache = null;

    public array $selectedSummaryOrderIds = [];

    public string $summarySearch = '';

    #[Locked]
    public ?int $summarySeasonId = null;

    public ?int $summaryBrandId = null;

    public ?int $summaryOrderSheetTypeId = null;

    public ?string $summaryFilledFilter = null;

    public ?string $summaryStatus = null;

    public ?string $summarySalesRepCode = null;

    public ?string $summaryCurrency = null;

    public bool $summaryLoaded = false;

    #[Locked]
    public bool $loadOnInit = false;

    public bool $showErpExportModal = false;

    public string $erpExportNote = '';

    public string $erpExportDeliveryDate = '';

    #[Locked]
    public array $erpExportOrderIds = [];

    public function openBulkSubmission(): void
    {
        $this->resetValidation('selectedSummaryOrderIds');
        $orders = app(OrderSubmissionService::class)->selectedOrders($this->selectedSummaryOrderIds);
        $this->dispatch('open-order-bulk-submission', orderIds: $orders->modelKeys())->to(OrderBulkSubmission::class);
    }

    #[On('orders-bulk-submitted')]
    public function refreshAfterBulkSubmission(): void
    {
        $this->selectedSummaryOrderIds = [];
        $this->refreshSummary();
    }

    public function getCanExportErpProperty(): bool
    {
        return $this->canSendErpApi;
    }

    public function getCanViewOrderCoverageProperty(): bool
    {
        $user = auth('partner')->user();

        return $user?->active && $user->role === PartnerUser::ROLE_SALES_REP;
    }

    public function openErpExport(): void
    {
        $orders = app(ErpOrderExportService::class)->selectedOrders($this->selectedSummaryOrderIds);
        $this->resetValidation();
        $this->erpExportOrderIds = $orders->pluck('id')->all();
        $this->erpExportNote = '';
        $this->erpExportDeliveryDate = '';
        $this->showErpExportModal = true;
    }

    public function getCanSendErpApiProperty(): bool
    {
        return app(ErpOrderApiAuthorization::class)->adminFor(auth('partner')->user()) !== null;
    }

    public function openErpApi(): void
    {
        app(ErpOrderApiAuthorization::class)->authorize();
        $orders = app(ErpOrderExportService::class)->selectedOrders($this->selectedSummaryOrderIds);
        $this->dispatch('open-order-erp-api', orderIds: $orders->modelKeys())->to(OrderErpApiSubmission::class);
    }

    #[On('orders-erp-api-finished')]
    public function refreshAfterErpApi(): void
    {
        $this->selectedSummaryOrderIds = [];
        $this->refreshSummary();
    }

    public function closeErpExport(): void
    {
        $this->showErpExportModal = false;
        $this->erpExportOrderIds = [];
        $this->erpExportNote = '';
        $this->erpExportDeliveryDate = '';
        $this->resetValidation();
    }

    public function exportErpOrders()
    {
        $download = app(ErpOrderExportService::class)->download($this->erpExportOrderIds, [
            'erpExportNote' => $this->erpExportNote,
            'erpExportDeliveryDate' => $this->erpExportDeliveryDate,
        ]);
        $this->closeErpExport();

        return $download;
    }

    public function boot(): void
    {
        app()->setLocale((string) session('partner.locale', 'hu'));
    }

    public function mount(bool $loadOnInit = false): void
    {
        $this->loadOnInit = $loadOnInit;
        $filters = session('order_selector.summary_filters', []);

        $this->summarySearch = $filters['search'] ?? '';
        $this->summarySeasonId = PartnerSeasonContext::id();
        $this->summaryBrandId = $filters['brand_id'] ?? null;
        $this->summaryOrderSheetTypeId = $filters['order_sheet_type_id'] ?? null;
        $this->summaryCurrency = $filters['currency'] ?? null;
        $this->summaryFilledFilter = $filters['filled_filter'] ?? null;
        $this->summaryStatus = $filters['status'] ?? null;
        $this->summarySalesRepCode = $filters['sales_rep_code'] ?? null;
    }

    public function updated(string $property): void
    {
        if (! str_starts_with($property, 'summary')) {
            return;
        }

        $this->selectedSummaryOrderIds = [];
        $this->filteredSummariesCache = null;

        session([
            'order_selector.summary_filters' => [
                'search' => $this->summarySearch,
                'season_id' => $this->summarySeasonId,
                'brand_id' => $this->summaryBrandId,
                'order_sheet_type_id' => $this->summaryOrderSheetTypeId,
                'currency' => $this->summaryCurrency,
                'filled_filter' => $this->summaryFilledFilter,
                'status' => $this->summaryStatus,
                'sales_rep_code' => $this->summarySalesRepCode,
            ],
        ]);
    }

    public function updatedSelectedSummaryOrderIds(): void
    {
        $this->selectedSummaryOrderIds = collect($this->selectedSummaryOrderIds)
            ->map(fn ($id): string => (string) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function getAccessibleOrdersProperty(): Collection
    {
        if ($this->accessibleOrdersCache instanceof Collection) {
            return $this->accessibleOrdersCache;
        }

        $partnerUser = auth('partner')->user();

        if (! $partnerUser) {
            return $this->accessibleOrdersCache = collect();
        }

        return $this->accessibleOrdersCache = $partnerUser
            ->accessibleOrdersQuery()
            ->where('season_id', PartnerSeasonContext::id())
            ->with([
                'season',
                'brand',
                'partner',
                'partnerAddress.language',
                'orderSheetType',
                'orderType',
                'priceList.currency',
            ])
            ->orderBy('season_id')
            ->orderBy('brand_id')
            ->orderBy('partner_address_id')
            ->orderBy('order_sheet_type_id')
            ->get();
    }

    #[On('order-summary-tab-opened')]
    public function openSummaryTab(): void
    {
        if (! $this->summaryLoaded) {
            $this->loadSummary();
        }
    }

    public function loadSummary(): void
    {
        $key = $this->summaryCacheKey();
        $revision = app(OrderSummaryCacheVersion::class)->version();
        // Never persist uncommitted business data in the shared cache. Use an
        // in-process store for a caller that is inside a transaction.
        $cache = DB::connection()->transactionLevel() > 0 ? Cache::store('array') : Cache::store();
        $entry = $cache->get($key);
        if (is_array($entry) && ($entry['revision'] ?? null) === $revision && is_array($entry['rows'] ?? null)) {
            $summaries = $entry['rows'];
        } else {
            $summaries = app(SalesRepOrderSummaryService::class)->build($this->accessibleOrders)->values()->all();
            if (app(OrderSummaryCacheVersion::class)->version() === $revision) {
                // Stable key: revisions replace an entry rather than accumulating
                // a new large cache file after every order/price edit.
                $cache->put($key, ['revision' => $revision, 'rows' => $summaries], now()->addMinutes(5));
            }
        }
        $accessibleIds = $this->accessibleOrders->pluck('id')->flip();
        $summaries = collect($summaries)->filter(fn (array $row) => $accessibleIds->has((int) ($row['order_id'] ?? 0)))->values()->all();

        $this->salesRepOrderSummariesCache = collect($summaries);
        $this->filteredSummariesCache = null;
        $this->summaryLoaded = true;
    }

    #[On('order-summary-changed')]
    public function refreshSummary(): void
    {
        Cache::forget($this->summaryCacheKey());
        $this->accessibleOrdersCache = null;
        $this->salesRepOrderSummariesCache = null;
        $this->filteredSummariesCache = null;
        if ($this->summaryLoaded) {
            $this->loadSummary();
        }
    }

    #[On('partner-interface-language-changed')]
    public function refreshInterfaceLanguage(?string $locale = null): void
    {
        // The session is authoritative; the event payload cannot select a language.
        app()->setLocale((string) session('partner.locale', 'hu'));
        if ($this->summaryLoaded) {
            $this->accessibleOrdersCache = null;
            $this->salesRepOrderSummariesCache = null;
            $this->filteredSummariesCache = null;
            $this->loadSummary();
        }
    }

    public function getSalesRepOrderSummariesProperty(): Collection
    {
        if ($this->salesRepOrderSummariesCache instanceof Collection) {
            return $this->salesRepOrderSummariesCache;
        }

        if (! $this->summaryLoaded) {
            return collect();
        }

        // Re-evaluate current access and the shared data revision on every request.
        // A cache expiry/revocation must not show empty or stale cached rows.
        $this->loadSummary();

        return $this->salesRepOrderSummariesCache;
    }

    public function getFilteredSalesRepOrderSummariesProperty(): Collection
    {
        if ($this->filteredSummariesCache instanceof Collection) {
            return $this->filteredSummariesCache;
        }

        return $this->filteredSummariesCache = $this->salesRepOrderSummaries
            ->when($this->summarySearch, function (Collection $summaries) {
                $search = mb_strtolower(trim($this->summarySearch));

                return $summaries->filter(function (array $summary) use ($search): bool {
                    $haystack = mb_strtolower(implode(' ', [
                        $summary['partner_code'] ?? '',
                        $summary['partner_name'] ?? '',
                        $summary['address_code'] ?? '',
                        $summary['address_name'] ?? '',
                        $summary['address'] ?? '',
                        $summary['reference_number'] ?? '',
                        $summary['order_type'] ?? '',
                    ]));

                    return str_contains($haystack, $search);
                });
            })
            ->when(
                $this->summarySeasonId,
                fn (Collection $rows) => $rows->where(
                    'season_id',
                    (int) $this->summarySeasonId
                )
            )
            ->when(
                $this->summaryBrandId,
                fn (Collection $rows) => $rows->where(
                    'brand_id',
                    (int) $this->summaryBrandId
                )
            )
            ->when(
                $this->summaryOrderSheetTypeId,
                fn (Collection $rows) => $rows->where(
                    'order_sheet_type_id',
                    (int) $this->summaryOrderSheetTypeId
                )
            )
            ->when(
                filled($this->summaryStatus),
                fn (Collection $rows) => $rows->whereStrict('status', $this->summaryStatus)
            )
            ->when(
                filled($this->summarySalesRepCode),
                fn (Collection $rows) => $rows->whereStrict('sales_rep_erp_partner_code', $this->summarySalesRepCode)
            )
            ->when(
                $this->summaryFilledFilter === 'filled',
                fn (Collection $rows) => $rows->filter(
                    fn (array $row): bool => (int) ($row['quantity'] ?? 0) > 0
                )
            )
            ->when(
                $this->summaryFilledFilter === 'empty',
                fn (Collection $rows) => $rows->filter(
                    fn (array $row): bool => (int) ($row['quantity'] ?? 0) === 0
                )
            )
            ->when(
                $this->summaryCurrency,
                fn (Collection $rows) => $rows->where(
                    'currency',
                    $this->summaryCurrency
                )
            )
            ->values();
    }

    public function getSummaryCurrenciesProperty(): Collection
    {
        return $this->salesRepOrderSummaries
            ->pluck('currency')
            ->filter()
            ->unique()
            ->sort()
            ->values();
    }

    public function selectAllSummaryOrders(): void
    {
        $this->selectedSummaryOrderIds = $this->filteredSalesRepOrderSummaries
            ->pluck('order_id')
            ->map(fn ($id): string => (string) $id)
            ->values()
            ->all();
    }

    public function clearSelectedSummaryOrders(): void
    {
        $this->selectedSummaryOrderIds = [];
    }

    public function openSummaryOrder(int $orderId): void
    {
        $order = $this->accessibleOrders->firstWhere('id', $orderId);

        abort_unless($order instanceof Order, 403);

        session([
            'partner_order_selector.season_id' => (int) $order->season_id,
            'partner_order_selector.brand_id' => (int) $order->brand_id,
            'partner_order_selector.partner_address_id' => (int) $order->partner_address_id,
            'partner_order_selector.order_sheet_type_id' => (int) $order->order_sheet_type_id,
            'partner_order_selector.order_type_id' => (int) $order->order_type_id,
            'partner_order_selector.order_id' => (int) $order->id,
            'order_selector.open_order_id' => (int) $order->id,
        ]);

        $this->redirectRoute('partner.orders.select', navigate: true);
    }

    public function openSelectedSummaryOrders()
    {
        $selectedOrderIds = collect($this->selectedSummaryOrderIds)
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($selectedOrderIds->isEmpty()) {
            $this->addError(
                'selectedSummaryOrderIds',
                __('partner.select_at_least_one_order_for_summary')
            );

            return null;
        }

        $orders = $this->accessibleOrders
            ->whereIn('id', $selectedOrderIds)
            ->values();

        if ($orders->isEmpty()) {
            $this->addError(
                'selectedSummaryOrderIds',
                __('partner.selected_orders_not_available')
            );

            return null;
        }

        $combinationCount = $orders
            ->map(fn (Order $order): string => implode('-', [
                $order->season_id,
                $order->brand_id,
                $order->order_sheet_type_id,
            ]))
            ->unique()
            ->count();

        if ($combinationCount !== 1) {
            $this->addError(
                'selectedSummaryOrderIds',
                __('partner.only_same_summary_combination_allowed')
            );

            return null;
        }

        $firstOrder = $orders->first();

        return redirect()->route('partner.orders.summary', [
            'season' => $firstOrder->season_id,
            'brand' => $firstOrder->brand_id,
            'orderSheetType' => $firstOrder->order_sheet_type_id,
            'orders' => $selectedOrderIds->implode(','),
        ]);
    }

    public function exportSalesRepSummary()
    {
        return Excel::download(
            new SalesRepSummaryExport($this->filteredSalesRepOrderSummaries),
            __('partner.sales_rep_export_filename')
                .'-'
                .now()->format('Ymd-His')
                .'.xlsx'
        );
    }

    public function render()
    {
        $summaries = $this->summaryLoaded
            ? $this->salesRepOrderSummaries
            : collect();
        $salesReps = $this->salesRepOptions($summaries);

        return view('livewire.partner.sales-rep-order-summary', [
            'summarySeasons' => $this->summaryOptions(
                $summaries,
                'season_id',
                'season'
            ),
            'summaryBrands' => $this->summaryOptions(
                $summaries,
                'brand_id',
                'brand'
            ),
            'summaryOrderSheetTypes' => $this->summaryOptions(
                $summaries,
                'order_sheet_type_id',
                'type'
            ),
            'summaryStatuses' => $summaries
                ->map(fn (array $summary): array => [
                    'code' => (string) ($summary['status'] ?? ''),
                    'name' => (string) ($summary['status_label'] ?? ''),
                ])
                ->filter(fn (array $option): bool => $option['code'] !== '')
                ->unique('code')->sortBy('name')->values(),
            'summarySalesReps' => $salesReps,
            'summarySalesRepLabels' => $salesReps->pluck('name', 'code'),
        ]);
    }

    protected function salesRepOptions(Collection $summaries): Collection
    {
        $codes = $summaries->pluck('sales_rep_erp_partner_code')
            ->filter(fn ($code): bool => filled($code))->uniqueStrict()->values();

        if ($codes->isEmpty()) {
            return collect();
        }

        $names = Partner::query()->whereIn('erp_partner_code', $codes)->pluck('name', 'erp_partner_code');

        return $codes->map(fn ($code): array => [
            'code' => (string) $code,
            'name' => filled($names->get($code)) ? $code.' – '.$names->get($code) : (string) $code,
        ])->sortBy('name')->values();
    }

    protected function summaryOptions(
        Collection $summaries,
        string $idKey,
        string $nameKey
    ): Collection {
        return $summaries
            ->map(fn (array $summary): array => [
                'id' => (int) ($summary[$idKey] ?? 0),
                'name' => (string) ($summary[$nameKey] ?? ''),
            ])
            ->filter(fn (array $option): bool => $option['id'] > 0)
            ->unique('id')
            ->sortBy('name')
            ->values();
    }

    protected function summaryCacheKey(): string
    {
        $context = [(int) auth('partner')->id(), PartnerSeasonContext::id(), app()->getLocale(),
            app(LanguageResolver::class)->resolve()?->id,
            $this->accessibleOrders->pluck('id')->all()];

        return 'order-selector:sales-rep-summary:v5:'.hash('sha256', json_encode($context, JSON_THROW_ON_ERROR));
    }
}
