<?php

namespace App\Console\Commands;

use App\Models\MarketPaymentAttempt;
use App\Services\Payments\HostedMarketMerchant;
use App\Services\Payments\HostedMarketGateway;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class DispatchHostedMarketPayments extends Command
{
    protected $signature='market-payments:dispatch-sandbox {--limit=25}';
    protected $description='Dispatch queued private sandbox intents once; quarantine abandoned claims.';
    public function handle(HostedMarketGateway $gateway): int
    {
        if (!HostedMarketMerchant::enabled()) {$this->line('Hosted sandbox disabled.');return self::SUCCESS;}
        $limit=filter_var($this->option('limit'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);
        if (!$limit) {return self::INVALID;}
        foreach (DB::table('market_hosted_intents')->where('state','claiming')->where('claimed_at','<',now()->subMinutes(5))
            ->orderBy('attempt_id')->limit($limit)->pluck('attempt_id') as $id) {$gateway->hold((int)$id);}
        $queued=DB::table('market_hosted_intents')->where('state','queued')->orderBy('attempt_id')->limit($limit)->pluck('attempt_id');
        foreach (MarketPaymentAttempt::whereKey($queued->all())->get() as $a) {$gateway->issue($a);}
        return self::SUCCESS;
    }
}
