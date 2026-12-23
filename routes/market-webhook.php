<?php

use App\Http\Controllers\Payment\HostedMarketWebhookController;
use Illuminate\Support\Facades\Route;

// Registered outside web/api middleware groups: no browser cookie, locale or CSRF state.
Route::post('/payments/market/myfatoorah/webhook/{country}', HostedMarketWebhookController::class)
    ->whereIn('country', ['AE', 'QA', 'OM'])
    ->middleware('throttle:120,1,market_hosted_webhook')
    ->name('payments.market.myfatoorah.webhook');
