<?php

namespace App\Http\Controllers;

use App\Services\Storefront\StoreCountryContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class StoreCountrySelectionController
{
    public function __invoke(Request $request): Response
    {
        abort_unless(config('app.multi_country'), 404);
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        $code = app(StoreCountryContext::class)->selectable($body['country'] ?? null);

        if ($code === null) {
            $message = __('store.country_choice_unavailable');
            $response = $request->expectsJson()
                ? response()->json(['message' => $message, 'errors' => ['country' => [$message]]], 422)
                : redirect()->route('home')->withErrors(['country' => $message]);
        } else {
            // Do not store source IP, inferred country, request headers, or precise location.
            $request->session()->put(StoreCountryContext::SESSION_KEY, $code);
            $response = $request->expectsJson() ? response()->noContent() : redirect()->route('home');
        }

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
