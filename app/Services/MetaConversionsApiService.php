<?php

namespace App\Services;

use App\Models\MetaEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class MetaConversionsApiService
{
    public function deliver(int $id): void
    {
        if (! config('meta.capi_enabled') || blank(config('meta.access_token'))
            || ! preg_match('/^[0-9]+$/D', (string) config('meta.pixel_id'))
            || ! preg_match('/^v[0-9]+\.[0-9]+$/D', (string) config('meta.api_version'))) {
            return;
        }

        // Atomic lease prevents simultaneous workers; crashes expire after 60 seconds.
        $claimed = MetaEvent::whereKey($id)->where('capi_enabled', true)->whereNull('sent_at')
            ->where('attempts', '<', 8)->where('created_at', '>=', now()->subDay())
            ->where('available_at', '<=', now())
            ->update(['available_at' => now()->addMinute(), 'attempts' => DB::raw('attempts + 1')]);
        if (! $claimed) {
            return;
        }
        $event = MetaEvent::findOrFail($id);
        try {
            $payload = ['data' => [$event->payload]];
            if (filled(config('meta.test_event_code'))) {
                $payload['test_event_code'] = config('meta.test_event_code');
            }
            $response = Http::withToken(config('meta.access_token'))->acceptJson()
                ->connectTimeout(2)->timeout(5)->withoutRedirecting()
                ->post('https://graph.facebook.com/'.config('meta.api_version').'/'.$event->pixel_id.'/events', $payload);
            if ($response->successful() && (int) $response->json('events_received') === 1) {
                $event->update(['sent_at' => now()]);

                return;
            }
            $status = $response->status();
        } catch (Throwable) {
            $status = null;
        }
        $event->update(['available_at' => now()->addSeconds(min(3600, 30 * (2 ** $event->attempts)))]);
        Log::warning('Meta delivery failed; bounded retry scheduled.', [
            'event_id' => $event->event_id, 'status' => $status, 'attempt' => $event->attempts,
        ]);
    }
}
