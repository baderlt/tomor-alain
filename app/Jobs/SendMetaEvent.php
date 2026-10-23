<?php

namespace App\Jobs;

use App\Services\MetaConversionsApiService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendMetaEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 15;

    public function __construct(public readonly int $eventId) {}

    public function handle(MetaConversionsApiService $service): void
    {
        try {
            $service->deliver($this->eventId);
        } catch (Throwable) {
            Log::warning('Meta worker deferred delivery to scheduled recovery.', ['id' => $this->eventId]);
        }
    }
}
