<?php

namespace App\Services\Partner;

use App\Models\Order;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SalesRepOrderSummaryService
{
    public function build(Collection $orders): Collection
    {
        $startedAt = microtime(true);
        if ($orders->isEmpty()) {
            return collect();
        }

        // Eager-load in batches even for callers other than the order selector.
        (new ModelCollection($orders->all()))->loadMissing([
            'priceList.currency', 'partner', 'partnerAddress', 'season', 'brand',
            'orderSheetType', 'orderType',
        ]);

        // Aggregate packs BEFORE joining prices: component rows must not multiply
        // either the quantity or the price. Preserve the existing >0 pack fallback.
        $packs = DB::table('item_assortments')
            ->select('assortment_sku_id')->selectRaw('SUM(quantity) AS total_quantity')
            ->groupBy('assortment_sku_id');
        $quantity = 'order_items.quantity * CASE WHEN packs.total_quantity > 0 THEN packs.total_quantity ELSE 1 END';
        $totals = DB::table('order_items')
            ->join('skus', 'skus.id', '=', 'order_items.sku_id')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('price_lists', 'price_lists.id', '=', 'orders.price_list_id')
            ->leftJoinSub($packs, 'packs', fn ($join) => $join->on('packs.assortment_sku_id', '=', 'skus.id'))
            ->leftJoin('price_list_items as wholesale', fn ($join) => $join
                ->on('wholesale.price_list_id', '=', 'orders.price_list_id')
                ->on('wholesale.season_id', '=', 'orders.season_id')
                ->on('wholesale.product_id', '=', 'skus.product_id'))
            ->leftJoin('price_list_items as retail', fn ($join) => $join
                ->on('retail.price_list_id', '=', 'price_lists.retail_price_list_id')
                ->on('retail.season_id', '=', 'orders.season_id')
                ->on('retail.product_id', '=', 'skus.product_id'))
            ->whereIn('order_items.order_id', $orders->pluck('id')->all())
            ->groupBy('order_items.order_id')->select('order_items.order_id')
            ->selectRaw('SUM('.$quantity.') AS quantity')
            ->selectRaw('SUM(('.$quantity.') * COALESCE(wholesale.net_price, 0)) AS wholesale_value')
            ->selectRaw('SUM(('.$quantity.') * COALESCE(retail.net_price, 0)) AS retail_value')
            ->get()->keyBy('order_id');

        Log::info('SummaryService: SQL order aggregation', [
            'order_count' => $orders->count(), 'result_rows' => $totals->count(),
            'duration_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ]);

        $exchangeRates = [];
        $currencyIds = $orders->pluck('priceList.currency_id')->filter()->unique()->values()->all();
        if ($currencyIds !== []) {
            foreach (DB::table('exchange_rates')
                ->whereIn('season_id', $orders->pluck('season_id')->unique()->all())
                ->whereIn('currency_id', $currencyIds)->where('active', true)
                ->get(['season_id', 'currency_id', 'rate_to_huf']) as $row) {
                $exchangeRates[$row->season_id.':'.$row->currency_id] = (float) $row->rate_to_huf;
            }
        }

        // Model::translate() resolves a new translation service each time. Resolve
        // each distinct label once, not twice per order (thousands of SQL queries).
        $sheetNames = [];
        $typeNames = [];
        $summaries = $orders->map(function (Order $order) use ($totals, $exchangeRates, &$sheetNames, &$typeNames): array {
            $total = $totals->get($order->id);
            $wholesale = (float) ($total->wholesale_value ?? 0);
            $retail = (float) ($total->retail_value ?? 0);
            $currencyId = $order->priceList?->currency_id;
            $rate = $currencyId ? ($exchangeRates[$order->season_id.':'.$currencyId] ?? 1.0) : 1.0;

            if ($order->orderSheetType && ! array_key_exists($order->order_sheet_type_id, $sheetNames)) {
                $sheetNames[$order->order_sheet_type_id] = $order->orderSheetType->translate('name');
            }
            if ($order->orderType && ! array_key_exists($order->order_type_id, $typeNames)) {
                $typeNames[$order->order_type_id] = $order->orderType->translate('name');
            }

            return [
                'order_id' => (int) $order->id,
                'season_id' => (int) $order->season_id,
                'brand_id' => (int) $order->brand_id,
                'order_sheet_type_id' => (int) $order->order_sheet_type_id,
                'partner_code' => $order->partner?->erp_partner_code ?? '',
                'partner_name' => $order->partner?->name ?? '',
                'sales_rep_erp_partner_code' => $order->partner?->sales_rep_erp_partner_code ?? '',
                'address_code' => (string) ($order->partnerAddress?->addrid ?? ''),
                'address_name' => $order->partnerAddress?->name ?? $order->partnerAddress?->addrid ?? '',
                'address' => $this->formatAddress($order->partnerAddress),
                'season' => $order->season?->name ?? '',
                'brand' => $order->brand?->name ?? '',
                'type' => $sheetNames[$order->order_sheet_type_id] ?? null,
                'reference_number' => $order->reference_number ?? '',
                'order_type' => $typeNames[$order->order_type_id] ?? null,
                'status' => $order->status,
                'status_label' => $order->statusLabel(),
                'status_icon' => match ($order->status) {
                    'loaded' => '📥', 'submitted' => '✅', 'draft' => '📝', default => '⏳',
                },
                'currency' => $order->priceList?->currency?->symbol ?? $order->priceList?->currency?->code ?? '',
                'quantity' => (int) ($total->quantity ?? 0),
                'wholesale_value' => $wholesale,
                'retail_value' => $retail,
                'wholesale_value_huf' => $wholesale * $rate,
                'retail_value_huf' => $retail * $rate,
                'rate_to_huf' => $rate,
            ];
        })->values();

        Log::info('SummaryService: TOTAL', [
            'duration_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ]);

        return $summaries;
    }

    protected function formatAddress($address): string
    {
        if (! $address) {
            return '';
        }

        return trim(collect([
            $address->country_code ?? null,
            trim(collect([$address->zip ?? $address->postal_code ?? null, $address->city ?? null])->filter()->implode(' ')),
            $address->street ?? $address->address ?? null,
        ])->filter()->implode(' - '));
    }
}
