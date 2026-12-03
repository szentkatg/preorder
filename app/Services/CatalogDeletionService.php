<?php

namespace App\Services;

use App\Models\Color;
use App\Models\Product;
use App\Models\Sku;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CatalogDeletionService
{
    public function assertCanDelete(Model $record): void
    {
        if (! in_array($record::class, [Product::class, Color::class, Sku::class], true)) {
            throw new InvalidArgumentException('Unsupported catalog model.');
        }

        $fresh = $record->newQuery()->findOrFail($record->getKey());
        $productId = $fresh instanceof Product ? $fresh->getKey() : $fresh->product_id;
        $product = Product::findOrFail($productId);
        $label = $fresh instanceof Sku ? $fresh->sku_code : $product->model_code;
        if ($fresh instanceof Color) {
            $label .= ' / '.$fresh->code;
        }

        if ($product->visible_to_partners) {
            throw new DomainException(__('catalog.delete_visible', ['item' => $label]));
        }

        $skus = DB::table('skus')->select('id');
        if ($fresh instanceof Product) {
            $skus->where('product_id', $fresh->getKey());
        } elseif ($fresh instanceof Color) {
            $skus->where('color_id', $fresh->getKey());
        } else {
            $skus->where('id', $fresh->getKey());
        }

        $ordered = DB::table('order_items')->whereIn('sku_id', clone $skus)->exists();
        $orderedAsComponent = DB::table('item_assortments')
            ->join('order_items', 'order_items.sku_id', '=', 'item_assortments.assortment_sku_id')
            ->whereIn('item_assortments.component_sku_id', $skus)->exists();

        if ($ordered || $orderedAsComponent) {
            throw new DomainException(__('catalog.delete_ordered', ['item' => $label]));
        }
    }

    /** All selected records are checked before any deletion; failure rolls back the whole batch. */
    public function delete(iterable $records): int
    {
        $records = collect($records);

        return DB::transaction(function () use ($records): int {
            $productIds = $records->map(fn (Model $record) => $record instanceof Product ? $record->getKey() : $record->product_id)
                ->unique()->sort()->values();
            Product::whereKey($productIds)->orderBy('id')->lockForUpdate()->get();

            $freshRecords = $records->map(fn (Model $record) => $record->newQuery()
                ->whereKey($record->getKey())->lockForUpdate()->firstOrFail());

            foreach ($freshRecords as $record) {
                $this->assertCanDelete($record);
            }
            foreach ($freshRecords as $record) {
                if (! $record->delete()) {
                    throw new DomainException(__('catalog.delete_failed'));
                }
            }

            return $freshRecords->count();
        });
    }
}
