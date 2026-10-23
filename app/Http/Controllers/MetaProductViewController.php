<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\MetaEventData;
use App\Services\MetaTracking;
use Illuminate\Http\JsonResponse;

class MetaProductViewController extends Controller
{
    public function __invoke(Product $product, MetaTracking $tracking, MetaEventData $data): JsonResponse
    {
        abort_unless($product->is_active, 404);
        $event = $tracking->record('ViewContent', fn () => $data->displayedProduct($product));

        return response()->json(['meta_event' => $event]);
    }
}
