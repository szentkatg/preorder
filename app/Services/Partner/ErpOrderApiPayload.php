<?php

namespace App\Services\Partner;

use App\Models\Order;
use App\Models\PriceListItem;
use App\Models\Sku;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ErpOrderApiPayload
{
    public function normalizeOverrides(array $overrides): array
    {
        foreach (['partner_code', 'address_code', 'order_type'] as $key) {
            if (isset($overrides[$key]) && is_string($overrides[$key])) {
                $overrides[$key] = strtoupper(trim($overrides[$key]));
            }
        }
        $idRule = static function ($attribute, $value, $fail): void {
            $digits = ltrim(ltrim((string) $value, 'P'), '0');
            if ($digits === '' || strlen($digits) > 10 || (int) $digits > 2147483647) {
                $fail(__('partner.erp_api_numeric_id_invalid'));
            }
        };

        return Validator::make(['overrides' => $overrides], [
            'overrides' => ['array:partner_code,address_code,order_type'],
            'overrides.partner_code' => ['bail', 'sometimes', 'required', 'string', 'regex:/^P?[0-9]{1,10}$/D', $idRule],
            'overrides.address_code' => ['bail', 'sometimes', 'required', 'string', 'regex:/^[0-9]{1,10}$/D', $idRule],
            'overrides.order_type' => ['bail', 'sometimes', 'required', 'string', 'max:32', 'regex:/^[A-Z0-9_-]+$/D', Rule::exists('order_types', 'code')->where('active', true)],
        ])->validate()['overrides'];
    }

    public function build(int $orderId, string $note, array $overrides = []): array
    {
        app(ErpOrderApiAuthorization::class)->authorize();
        $overrides = $this->normalizeOverrides($overrides);
        Validator::make(['erpApiNote' => $note], ['erpApiNote' => ['string', 'max:250']])->validate();
        $export = app(ErpOrderExportService::class);
        $order = $export->selectedOrders([$orderId])->sole();
        $order->loadMissing(['priceList.currency', 'currency']);
        $date = now('Europe/Budapest')->format('Y-m-d');
        // Reuse the XLSX export's exact substitution, deletion, assortment and sorting rules.
        // Its mandatory delivery date is only an internal XLSX argument, not an API field.
        $batch = $export->batches([$orderId], ['erpExportNote' => $note, 'erpExportDeliveryDate' => $date])->current();
        $rows = iterator_to_array($batch['rows'], false);
        if ($rows === [] || count($rows) > 50000) {
            $this->fail($order, __('partner.erp_api_empty_or_large'));
        }
        if (! $order->priceList?->active || ! in_array($order->priceList->type, ['wholesale', 'distributor'], true)
            || ! $order->currency?->active || $order->priceList->currency_id != $order->currency_id) {
            $this->fail($order, __('partner.erp_api_price_list_invalid'));
        }
        $country = strtoupper(trim((string) $order->partnerAddress->country));
        $currency = strtoupper(trim((string) $order->currency->code));
        if (! preg_match('/^[A-Z]{2}$/D', $country) || ! preg_match('/^[A-Z]{3}$/D', $currency)) {
            $this->fail($order, __('partner.erp_api_country_currency_invalid'));
        }
        $partnerCode = $overrides['partner_code'] ?? strtoupper(trim((string) $order->partner->erp_partner_code));
        $partnerId = $this->integer(ltrim(str_starts_with($partnerCode, 'P') ? substr($partnerCode, 1) : $partnerCode, '0'), $order);
        $addressId = $this->integer(ltrim($overrides['address_code'] ?? trim((string) $order->partnerAddress->addrid), '0'), $order);
        $skus = Sku::whereIn('sku_code', array_column($rows, 12))->with('assortmentComponents')->get()->keyBy('sku_code');
        $prices = PriceListItem::where('season_id', $order->season_id)->where('price_list_id', $order->price_list_id)
            ->whereIn('product_id', $skus->pluck('product_id')->unique())->get()->groupBy('product_id');
        $items = [];
        foreach ($rows as $index => $row) {
            $sku = $skus->get($row[12]);
            $offers = $sku ? $prices->get($sku->product_id) : null;
            if (! $sku || $offers?->count() !== 1 || ! is_numeric($offers->first()->net_price) || (float) $offers->first()->net_price <= 0) {
                $this->fail($order, __('partner.erp_api_price_missing', ['code' => $row[12]]));
            }
            $factor = 1;
            if ($sku->type === 'assortment') {
                $factor = 0;
                foreach ($sku->assortmentComponents as $component) {
                    if ((float) $component->quantity !== (float) (int) $component->quantity || (int) $component->quantity <= 0) {
                        $this->fail($order, __('partner.erp_api_pack_invalid', ['code' => $sku->sku_code]));
                    }
                    $factor += (int) $component->quantity;
                }
                if ($factor <= 0) {
                    $this->fail($order, __('partner.erp_api_pack_invalid', ['code' => $sku->sku_code]));
                }
            }
            $price = BigDecimal::of((string) $offers->first()->net_price)->multipliedBy($factor);
            if ($price->isGreaterThan('99999999999.9999')) {
                $this->fail($order, __('partner.erp_api_price_missing', ['code' => $row[12]]));
            }
            $items[] = ['CartId' => $index + 1, 'ItemCode' => (string) $row[12], 'Quantity' => $this->integer((string) $row[18], $order),
                'OrignalSelPrc' => $price->toFloat(), 'SelPrc' => $price->toFloat()];
        }

        return ['Create' => ['Sorddocid' => $overrides['order_type'] ?? $order->orderType->code, 'OrderNumber' => $order->reference_number,
            'OrderDate' => $date, 'Note' => $note, 'Partnid' => $partnerId, 'ShippingAddrid' => $addressId,
            'ShippingId' => 'GH', 'PaymentId' => 'UT', 'Cart' => ['Curid' => $currency, 'CountryId' => $country, 'Items' => $items]]];
    }

    public function hash(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function integer(string $value, Order $order): int
    {
        if (! ctype_digit($value) || strlen($value) > 10 || (int) $value < 1 || (int) $value > 2147483647) {
            $this->fail($order, __('partner.erp_api_numeric_id_invalid'));
        }

        return (int) $value;
    }

    private function fail(Order $order, string $reason): never
    {
        throw ValidationException::withMessages(['erpApi' => $order->reference_number.': '.$reason]);
    }
}
