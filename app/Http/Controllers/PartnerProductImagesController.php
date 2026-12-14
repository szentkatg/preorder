<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderShareLink;
use App\Models\Product;
use App\Services\Partner\PartnerSeasonContext;
use App\Services\Partner\ProductImageGallery;
use Illuminate\Http\JsonResponse;

class PartnerProductImagesController extends Controller
{
    public function show(Order $order, Product $product, ProductImageGallery $gallery): JsonResponse
    {
        $user = auth('partner')->user();
        abort_unless($user?->active && $user->canAccessOrder($order), 403);
        PartnerSeasonContext::assertMatches($order->season_id);

        return $this->response($gallery->forOrder($order, $product));
    }

    public function shared(OrderShareLink $shareLink, Product $product, ProductImageGallery $gallery): JsonResponse
    {
        abort_unless($shareLink->isAvailable(), 404);

        return $this->response($gallery->forOrder($shareLink->order()->firstOrFail(), $product));
    }

    private function response(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }
}
