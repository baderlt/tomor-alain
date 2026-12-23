<?php

namespace App\Console\Commands;

use App\Models\MarketNotificationOutbox;
use App\Services\Storefront\MarketNotifications;
use Illuminate\Console\Command;

final class QueueDueMarketNotices extends Command
{
    protected $signature='market-notices:queue-due {--limit=100 : Maximum number of eligible staged notices}';
    protected $description='Queue due private notification simulations, without contacting a provider.';

    public function handle(): int
    {
        if (!MarketNotifications::enabled()) {$this->line('Private notification preview is off.');return self::SUCCESS;}
        $n=filter_var($this->option('limit'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>500]]);
        if ($n===false) {$this->error('Limit must be 1–500.');return self::INVALID;}
        $query=MarketNotificationOutbox::where(static function($due){
          $due->where(static function($q){
            $q->whereIn('status',['pending','retryable'])
                ->where(static fn($d)=>$d->whereNull('available_at')->orWhere('available_at','<=',now()));
        })->orWhere(static function($q){
            $q->where('status','processing')
                ->where(static fn($d)=>$d->whereNull('lease_expires_at')->orWhere('lease_expires_at','<=',now()));
          });
        });
        if (!\App\Services\Storefront\MarketPayments::enabled()) {
            // Do not keep waking paused online-market rows when only COD notifications are enabled.
            $query->whereHas('order',static fn($q)=>$q->where('payment_method','cod'));
        }
        if (!\App\Services\Notifications\StagingTwilioTransport::selected()) {$query->whereNull('transport');}
        $ids=$query->orderBy('id')->limit($n)->pluck('id');
        $enqueued=0;
        foreach ($ids as $id) {if (MarketNotifications::enqueue((int)$id)) {$enqueued++;}}
        $this->line('Queued private simulations: '.$enqueued.'.');return self::SUCCESS;
    }
}
