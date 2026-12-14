<?php

namespace App\Services\Partner;

use App\Models\Catalog;
use App\Models\Order;
use App\Models\Product;

class ProductImageGallery
{
    public function forOrder(Order $order, Product $product): array
    {
        PartnerSeasonVisibility::assertVisible($order->season_id);
        abort_unless($product->active && $product->visible_to_partners
            && (int) $product->season_id === (int) $order->season_id
            && (int) $product->brand_id === (int) $order->brand_id
            && (int) $product->order_sheet_type_id === (int) $order->order_sheet_type_id, 404);

        $groups = [];
        $catalog = Catalog::query()->where('season_id', $order->season_id)->where('brand_id', $order->brand_id)
            ->where('order_sheet_type_id', $order->order_sheet_type_id)->where('active', true)->orderBy('id')->first();
        if ($catalog && $product->catalog_page) {
            $page = (int) $product->catalog_page + (int) $catalog->page_offset;
            if ($page > 0) {
                $groups[] = ['key' => 'catalog', 'title' => __('partner.catalog_page').': '.$product->catalog_page,
                    'type' => 'catalog', 'images' => [['url' => asset('catalog-pages/'.trim($catalog->image_folder, '/').'/page-'.str_pad((string) $page, 3, '0', STR_PAD_LEFT).'.jpg')]]];
            }
        }

        // Keep the first occurrence of each color in its existing image order,
        // then place every other photo of that color beside it (stable ties by ID).
        $images = $product->colorImages()->with('color')->where('active', true)->orderBy('sort_order')->orderBy('id')->get();
        foreach ($images->groupBy(fn ($image) => $image->color_id ?? 'model') as $key => $colorImages) {
            $groups[] = ['key' => 'color-'.$key, 'title' => (string) ($colorImages->first()->color?->name_hu ?? $product->name_hu),
                'type' => 'product', 'images' => $colorImages->map(fn ($image) => [
                    'url' => preg_match('~^https?://~i', $image->image_url) ? $image->image_url : asset(ltrim($image->image_url, '/')),
                ])->values()->all()];
        }

        return ['title' => $product->model_code.' - '.$product->name_hu, 'groups' => $groups];
    }
}
