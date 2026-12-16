<?php

namespace App\Services\Orders;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class OrderTotalsQuery
{
    public const COLUMNS = ['total_ordered_units', 'total_effective_quantity', 'total_value'];

    public static function apply(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('orders.*');
        }
        foreach (self::COLUMNS as $column) {
            $query->addSelect(['admin_'.$column => self::forColumn($column)]);
        }

        return $query;
    }

    public static function forColumn(string $column): ?QueryBuilder
    {
        if (! in_array($column, self::COLUMNS, true)) {
            return null;
        }

        $query = DB::table('order_items')->whereColumn('order_items.order_id', 'orders.id');
        if ($column === 'total_effective_quantity') {
            // Pre-aggregate components so a pack with multiple sizes cannot
            // multiply an order row. Keep the model accessor's > 0 fallback.
            $packs = DB::table('item_assortments')->select('assortment_sku_id')
                ->selectRaw('SUM(quantity) AS content')->groupBy('assortment_sku_id');

            return $query->leftJoinSub($packs, 'admin_order_packs', fn ($join) => $join
                ->on('admin_order_packs.assortment_sku_id', '=', 'order_items.sku_id'))
                ->selectRaw('COALESCE(SUM(order_items.quantity * CASE WHEN admin_order_packs.content > 0 THEN admin_order_packs.content ELSE 1 END), 0)');
        }

        // The admin list shows stored line totals, NOT current price-list values.
        $field = $column === 'total_ordered_units' ? 'quantity' : 'line_total';

        return $query->selectRaw('COALESCE(SUM(order_items.'.$field.'), 0)');
    }
}
