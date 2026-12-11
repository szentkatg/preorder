<?php

namespace App\Services\Partner;

use App\Models\Order;
use App\Models\PriceList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ErpOrderApiPricing
{
    public function normalize(mixed $source): string
    {
        $source = is_string($source) ? trim($source) : $source;
        Validator::make(['priceSource' => $source], [
            'priceSource' => ['required', 'string', 'regex:/^(order|none|list:[1-9][0-9]{0,9})$/D'],
        ], ['priceSource.required' => __('partner.erp_api_price_source_invalid'),
            'priceSource.string' => __('partner.erp_api_price_source_invalid'),
            'priceSource.regex' => __('partner.erp_api_price_source_invalid')])->validate();

        return $source;
    }

    private function priceLists(): Builder
    {
        return PriceList::query()->where('active', true)->whereIn('type', ['wholesale', 'distributor'])
            ->whereHas('currency', fn ($query) => $query->where('active', true));
    }

    public function options(int $seasonId): array
    {
        return $this->priceLists()->whereHas('items', fn ($query) => $query->where('season_id', $seasonId))
            ->with('currency')->orderBy('code')->get()->mapWithKeys(fn (PriceList $list) => [
                'list:'.$list->id => $list->code.' — '.$list->translate('name').' ('.$list->currency->code.')',
            ])->all();
    }

    /** @return array{list: ?PriceList, currency: string, without_prices: bool} */
    public function resolve(Order $order, string $source): array
    {
        $source = $this->normalize($source);
        $order->loadMissing(['priceList.currency', 'currency']);
        if (str_starts_with($source, 'list:')) {
            $list = $this->priceLists()->whereHas('items', fn ($query) => $query->where('season_id', $order->season_id))
                ->with('currency')->find(substr($source, 5));
            if (! $list) {
                throw ValidationException::withMessages(['priceSource' => __('partner.erp_api_price_source_invalid')]);
            }
            $currency = $list->currency;
        } else {
            $list = $source === 'none' ? null : $order->priceList;
            $currency = $order->currency;
            if (! $currency?->active || ($source === 'order' && (! $list?->active
                || ! in_array($list->type, ['wholesale', 'distributor'], true) || $list->currency_id != $order->currency_id))) {
                throw ValidationException::withMessages(['erpApi' => $order->reference_number.': '.__('partner.erp_api_price_list_invalid')]);
            }
        }

        return ['list' => $list, 'currency' => strtoupper(trim((string) $currency->code)), 'without_prices' => $source === 'none'];
    }

    public function description(string $source, string $currency): string
    {
        $source = $this->normalize($source);
        $label = match ($source) {
            'order' => __('partner.erp_api_prices_order'),
            'none' => __('partner.erp_api_prices_none'),
            default => 'list:'.substr($source, 5).' / '.mb_substr((string) PriceList::whereKey(substr($source, 5))->value('code'), 0, 100),
        };

        return __('partner.erp_api_pricing_audit', ['source' => $label, 'currency' => $currency]);
    }
}
