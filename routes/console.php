<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('meta:deliver')->everyMinute()->withoutOverlapping();

// Only the isolated preview's disabled-by-default scheduler ever consults its ledger.
if (\App\Services\Storefront\MarketNotifications::enabled()) {
    Schedule::command('market-notices:queue-due --limit=100')->everyMinute()->withoutOverlapping();
}

if (\App\Services\Payments\HostedMarketMerchant::enabled()) {
    Schedule::command('market-payments:dispatch-sandbox --limit=25')->everyMinute()->withoutOverlapping();
}

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
