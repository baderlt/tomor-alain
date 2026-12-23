<?php

namespace App\Jobs;

use App\Models\MarketNotificationOutbox;
use App\Services\Storefront\MarketNoticeDelivery;
use App\Services\Storefront\MarketNotifications;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Serialized job data contains an outbox ID, never a recipient, full order or message body. */
class SimulateMarketAdminNotice implements ShouldQueue
{
    use Dispatchable,InteractsWithQueue,Queueable;
    public int $tries=4;
    public function __construct(public readonly int $outboxId) {$this->onQueue('market-notifications-preview');}
    public function backoff(): array {return [30,120,600];}
    public function handle(MarketNoticeDelivery $worker): void
    {
        if (!MarketNotifications::enabled()) {return;}
        try {
            $result=$worker->process($this->outboxId);
            if ($result==='retryable') {
                $due=MarketNotificationOutbox::whereKey($this->outboxId)->value('available_at');
                if ($due) {$this->release(max(1,\Illuminate\Support\Carbon::parse($due)->timestamp-now()->timestamp));}
            }
        } catch (\Throwable) {
            // Even SQL errors must not leak request payloads, credentials or destination values into failed_jobs.
            throw new \RuntimeException('Staged notification worker unavailable.');
        }
    }
}
