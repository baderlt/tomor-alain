<?php

namespace App\Services\Payments;

use App\Models\PaymentMethod;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class TabbyWebhookRegistration
{
    public const URL = 'https://baynounh.com/payments/tabby/webhook';

    public function status(PaymentMethod $method, string $environment): string
    {
        $settings = $method->settings ?? [];
        $saved = $settings['webhook_registration_'.$environment] ?? null;
        if ($settings['webhook_registration_failed_'.$environment] ?? false) return 'failed';
        if (! is_array($saved) || empty($saved['id'])) return 'not_connected';

        return ($saved['fingerprints'] ?? null) === $this->fingerprints($settings, $environment) && ($saved['url'] ?? null) === self::URL
            ? 'connected' : 'reconnect_required';
    }

    public function connect(string $environment): string
    {
        if (! in_array($environment, ['test', 'live'], true)) abort(404);

        return Cache::lock('tabby-webhook-registration:'.$environment, 45)->block(5, function () use ($environment): string {
            $method = PaymentMethod::where('code', 'tabby')->firstOrFail();
            $settings = $method->settings ?? [];
            $key = $settings[$environment.'_secret_key'] ?? null;
            $merchant = $settings['merchant_code'] ?? null;
            $secret = $settings[$environment.'_webhook_secret'] ?? null;
            try {
                if (! is_string($key) || ! is_string($merchant) || ! is_string($secret)
                    || $key === '' || $merchant === '' || $secret === ''
                    || ($environment === 'test' ? ! str_starts_with($key, 'sk_test_')
                        : ! str_starts_with($key, 'sk_') || str_starts_with($key, 'sk_test_'))) {
                    throw new RuntimeException('credentials');
                }
                $fingerprints = $this->fingerprints($settings, $environment);
                $saved = $settings['webhook_registration_'.$environment] ?? null;
                if ($this->status($method, $environment) === 'connected') return 'already_connected';

                $client = Http::withToken($key)->withHeaders(['X-Merchant-Code' => $merchant])
                    ->acceptJson()->connectTimeout(5)->timeout(15);
                $list = $client->get('https://api.tabby.ai/api/v1/webhooks');
                if (! $list->successful() || ! is_array($list->json())) throw new RuntimeException('list_'.$list->status());
                $webhooks = $list->json();
                if (isset($webhooks['webhooks'])) $webhooks = $webhooks['webhooks'];
                if (isset($webhooks['id'])) $webhooks = [$webhooks];
                if (! array_is_list($webhooks)) throw new RuntimeException('list_shape');
                $known = is_array($saved) ? collect($webhooks)->firstWhere('id', $saved['id'] ?? null) : null;
                if (is_array($saved) && ! $known) throw new RuntimeException('old_webhook_inaccessible');
                $matches = collect($webhooks)->filter(fn ($item) => is_array($item)
                    && ($item['url'] ?? null) === self::URL && data_get($item, 'header.title') === 'X-Auth-Key');
                if ($known && $matches->contains(fn ($item) => ($item['id'] ?? null) !== ($known['id'] ?? null))) {
                    throw new RuntimeException('multiple_webhooks');
                }
                if (! $known && $matches->count() > 1) throw new RuntimeException('multiple_webhooks');
                $known ??= $matches->first();
                $body = ['url' => self::URL, 'header' => ['title' => 'X-Auth-Key', 'value' => $secret]];
                if ($known && ($known['url'] ?? null) === self::URL && data_get($known, 'header.title') === 'X-Auth-Key'
                    && data_get($known, 'header.value') === $secret) {
                    $result = $known;
                } else {
                    $response = $known
                        ? $client->put('https://api.tabby.ai/api/v1/webhooks/'.rawurlencode($known['id']), $body)
                        : $client->post('https://api.tabby.ai/api/v1/webhooks', $body);
                    if (! $response->successful() || ! is_array($response->json())) throw new RuntimeException('write_'.$response->status());
                    $result = $response->json();
                }
                if (! is_string($result['id'] ?? null) || $result['id'] === '' || ($result['url'] ?? null) !== self::URL
                    || data_get($result, 'header.title') !== 'X-Auth-Key'
                    || data_get($result, 'header.value') !== $secret) throw new RuntimeException('response_mismatch');
                $method->refresh();
                $settings = $method->settings ?? [];
                if ($this->fingerprints($settings, $environment) !== $fingerprints) throw new RuntimeException('configuration_changed');
                $settings['webhook_registration_'.$environment] = [
                    'id' => $result['id'], 'environment' => $environment, 'url' => self::URL,
                    'fingerprints' => $fingerprints, 'registered_at' => now()->toIso8601String(),
                ];
                $settings['webhook_registration_failed_'.$environment] = false;
                $method->update(['settings' => $settings]);

                return $known ? 'reconnected' : 'connected';
            } catch (Throwable $exception) {
                Log::warning('Tabby webhook registration failed.', ['environment' => $environment,
                    'code' => $exception instanceof RuntimeException ? $exception->getMessage() : $exception::class]);
                $method->refresh();
                $settings = $method->settings ?? [];
                $settings['webhook_registration_failed_'.$environment] = true;
                $method->update(['settings' => $settings]);
                throw new RuntimeException('registration_failed', previous: $exception);
            }
        });
    }

    private function fingerprints(array $settings, string $environment): array
    {
        return collect(['merchant_code', $environment.'_secret_key', $environment.'_webhook_secret'])
            ->mapWithKeys(fn ($name) => [$name => hash_hmac('sha256', (string) ($settings[$name] ?? ''), config('app.key'))])->all();
    }
}
