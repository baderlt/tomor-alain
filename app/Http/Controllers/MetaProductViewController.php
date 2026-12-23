<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\MetaEventData;
use App\Services\MetaTracking;
use App\Services\Storefront\MarketPreview;
use Illuminate\Http\JsonResponse;

class MetaProductViewController extends Controller
{
    public function __invoke(Product $product, MetaTracking $tracking, MetaEventData $data): JsonResponse
    {
        abort_unless($product->is_active, 404);
        if (MarketPreview::enabled()) {
            // Preview browsing is not a live conversion; do not send legacy amounts or create duplicate events.
            return response()->json(['meta_event' => null])->withHeaders(['Cache-Control' => 'private, no-store']);
        }
        $event = $tracking->record('ViewContent', fn () => $data->displayedProduct($product));

        return response()->json(['meta_event' => $event]);
    }
}
