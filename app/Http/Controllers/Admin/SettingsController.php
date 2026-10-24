<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\MailSettingsRequest;
use App\Http\Requests\NotificationSettingsRequest;
use App\Http\Requests\PaymentSettingsRequest;
use App\Http\Requests\SettingsRequest;
use App\Models\HomepageSection;
use App\Models\NotificationChannel;
use App\Models\PaymentMethod;
use App\Models\Setting;
use App\Services\CartService;
use App\Services\ImageService;
use App\Services\Payments\MyFatoorahService;
use App\Services\Payments\TabbyService;
use App\Services\Payments\TabbyWebhookRegistration;
use App\Services\Payments\TamaraService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class SettingsController extends Controller
{
    public function edit(): View
    {
        $methods = PaymentMethod::query()->whereIn('code', ['cod', 'myfatoorah', 'tabby', 'tamara'])->get()->keyBy('code');
        $myFatoorah = $methods->get('myfatoorah');
        $myFatoorahSettings = $myFatoorah?->settings ?? [];
        $currencyCode = Setting::currencyCode();
        $myFatoorahAvailability = app(MyFatoorahService::class)->availabilityFor($currencyCode, $myFatoorah);
        $twilio = NotificationChannel::query()->where('code', NotificationChannel::TWILIO_WHATSAPP)->first();
        $twilioSettings = $twilio?->settings ?? [];
        $smtp = NotificationChannel::query()->where('code', NotificationChannel::SMTP_MAIL)->first();
        $smtpSettings = $smtp?->settings ?? [];

        return view('admin.settings.edit', [
            'settings' => Setting::pluck('value', 'key'),
            'sections' => HomepageSection::orderBy('sort_order')->get(),
            'paymentConfiguration' => [
                'cod' => ['enabled' => (bool) $methods->get('cod')?->is_active,
                    'show_on_home' => ($methods->get('cod')?->settings['show_on_home'] ?? true) === true,
                    'show_in_quick_product_popup' => ($methods->get('cod')?->settings['show_in_quick_product_popup'] ?? true) === true],
                'myfatoorah' => [
                    'enabled' => (bool) $myFatoorah?->is_active,
                    'show_on_home' => ($myFatoorahSettings['show_on_home'] ?? true) === true,
                    'show_in_quick_product_popup' => ($myFatoorahSettings['show_in_quick_product_popup'] ?? true) === true,
                    'environment' => $myFatoorah?->is_live ? 'live' : 'test',
                    'region' => $myFatoorahSettings['region'] ?? 'KWT',
                    'checkout_available' => $myFatoorahAvailability['available'],
                    'availability_reason' => $myFatoorahAvailability['reason'],
                    'currency' => $currencyCode,
                    'supported_currencies' => $myFatoorahAvailability['supported_currencies'] ?? [],
                    'test_api_key_masked' => $this->maskSecret($myFatoorahSettings['test_api_key'] ?? null),
                    'live_api_key_masked' => $this->maskSecret($myFatoorahSettings['live_api_key'] ?? null),
                    'test_webhook_secret_masked' => $this->maskSecret($myFatoorahSettings['test_webhook_secret'] ?? null),
                    'live_webhook_secret_masked' => $this->maskSecret($myFatoorahSettings['live_webhook_secret'] ?? null),
                ],
                'tabby' => $this->bnplConfiguration($methods->get('tabby'), 'tabby', $currencyCode),
                'tamara' => $this->bnplConfiguration($methods->get('tamara'), 'tamara', $currencyCode),
            ],
            'notificationConfiguration' => [
                'enabled' => (bool) $twilio?->is_active,
                'configured' => filled($twilioSettings['account_sid'] ?? null)
                    && filled($twilioSettings['auth_token'] ?? null)
                    && filled($twilioSettings['from'] ?? null)
                    && filled($twilioSettings['to'] ?? null),
                'account_sid_masked' => $this->maskSecret($twilioSettings['account_sid'] ?? null),
                'auth_token_masked' => $this->maskSecret($twilioSettings['auth_token'] ?? null),
                'from' => $twilioSettings['from'] ?? '',
                'to' => $twilioSettings['to'] ?? '',
                'content_sid' => $twilioSettings['content_sid'] ?? '',
                'failed_content_sid' => $twilioSettings['failed_content_sid'] ?? '',
            ],
            'mailConfiguration' => [
                'enabled' => (bool) $smtp?->is_active,
                'configured' => filled($smtpSettings['host'] ?? null)
                    && filled($smtpSettings['port'] ?? null)
                    && filled($smtpSettings['username'] ?? null)
                    && filled($smtpSettings['password'] ?? null)
                    && filled($smtpSettings['from_address'] ?? null),
                'host' => $smtpSettings['host'] ?? config('mail.mailers.smtp.host'),
                'port' => $smtpSettings['port'] ?? config('mail.mailers.smtp.port', 587),
                'username' => $smtpSettings['username'] ?? config('mail.mailers.smtp.username'),
                'encryption' => $smtpSettings['encryption'] ?? 'tls',
                'from_address' => $smtpSettings['from_address'] ?? config('mail.from.address'),
                'from_name' => $smtpSettings['from_name'] ?? config('mail.from.name'),
                'password_saved' => filled($smtpSettings['password'] ?? null),
            ],
        ]);
    }

    public function update(SettingsRequest $request, ImageService $images, CartService $cart): RedirectResponse
    {
        $data = $request->safe()->except(['logo', 'favicon', 'homepage_sections', 'section_titles']);
        $newImagePaths = [];
        $oldImagePaths = [];

        try {
            foreach (['logo', 'favicon'] as $field) {
                if ($request->hasFile($field)) {
                    $oldImagePaths[] = Setting::where('key', $field)->value('value');
                    try {
                        $data[$field] = $images->store($request->file($field), 'branding');
                    } catch (RuntimeException $exception) {
                        report($exception);
                        throw ValidationException::withMessages([$field => __('admin.image_invalid')]);
                    }
                    $newImagePaths[] = $data[$field];
                }
            }

            DB::transaction(function () use ($data, $request) {
                foreach ($data as $key => $value) {
                    Setting::updateOrCreate(['key' => $key], ['group' => $this->group($key), 'value' => $value, 'type' => str_contains($key, 'color') ? 'color' : 'text']);
                }
                $active = $request->input('homepage_sections', []);
                $titles = $request->input('section_titles', []);
                HomepageSection::query()->each(fn ($section) => $section->update([
                    'is_active' => in_array($section->key, $active, true),
                    'title_ar' => $titles[$section->id]['ar'] ?? $section->title_ar,
                    'title_fr' => $titles[$section->id]['en'] ?? $section->title_fr,
                    'title_en' => $titles[$section->id]['en'] ?? $section->title_en,
                ]));
            });
        } catch (Throwable $exception) {
            foreach ($newImagePaths as $path) {
                $images->delete($path);
            }

            throw $exception;
        }

        foreach (array_filter($oldImagePaths) as $path) {
            $images->delete($path);
        }

        // These run after commit; a cache failure must not delete committed images.
        Setting::clearCache();
        $cart->invalidate();

        return back()->with('success', __('admin.saved'));
    }

    public function payments(PaymentSettingsRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        DB::transaction(function () use ($validated, $request): void {
            $cod = PaymentMethod::query()->where('code', 'cod')->firstOrFail();
            $cod->update([
                'is_active' => $request->boolean('cod_enabled'),
                'settings' => $this->withStorefrontVisibility($cod->settings ?? [], $request, 'cod'),
            ]);

            $method = PaymentMethod::query()->where('code', 'myfatoorah')->firstOrFail();
            $settings = $method->settings ?? [];
            $settings = $this->withStorefrontVisibility($settings, $request, 'myfatoorah');
            $settings['region'] = $validated['myfatoorah_region'];

            foreach (['test_api_key', 'live_api_key', 'test_webhook_secret', 'live_webhook_secret'] as $secret) {
                $field = 'myfatoorah_'.$secret;
                if (filled($validated[$field] ?? null)) {
                    $settings[$secret] = trim($validated[$field]);
                }
            }

            $method->update([
                'is_active' => $request->boolean('myfatoorah_enabled'),
                'is_live' => $validated['myfatoorah_environment'] === 'live',
                'settings' => $settings,
            ]);

            foreach (['tabby', 'tamara'] as $provider) {
                $method = PaymentMethod::where('code', $provider)->firstOrFail();
                $settings = $method->settings ?? [];
                $settings = $this->withStorefrontVisibility($settings, $request, $provider);
                if ($provider === 'tabby' && filled($validated['tabby_merchant_code'] ?? null)) {
                    $settings['merchant_code'] = trim($validated['tabby_merchant_code']);
                }
                foreach (['min_amount', 'max_amount'] as $bound) {
                    if (array_key_exists($provider.'_'.$bound, $validated) && filled($validated[$provider.'_'.$bound])) {
                        $settings[$bound] = (float) $validated[$provider.'_'.$bound];
                    }
                }
                if (isset($validated[$provider.'_payment_fee_percentage'])) {
                    $settings['payment_fee_percentage'] = (float) $validated[$provider.'_payment_fee_percentage'];
                }
                $secrets = $provider === 'tabby' ? ['secret_key', 'webhook_secret', 'public_key'] : ['api_token', 'notification_token'];
                foreach (['test', 'live'] as $environment) {
                    foreach ($secrets as $secret) {
                        $field = "{$provider}_{$environment}_{$secret}";
                        if (filled($validated[$field] ?? null)) {
                            $settings["{$environment}_{$secret}"] = trim($validated[$field]);
                        }
                    }
                }
                $method->update([
                    'is_active' => $request->boolean($provider.'_enabled'),
                    'is_live' => ($validated[$provider.'_environment'] ?? ($method->is_live ? 'live' : 'test')) === 'live',
                    'settings' => $settings,
                ]);
            }
        });

        return back()->with('success', __('admin.saved'));
    }

    public function connectTabbyWebhook(string $environment, TabbyWebhookRegistration $registration): RedirectResponse
    {
        abort_unless(in_array($environment, ['test', 'live'], true), 404);
        try {
            $result = $registration->connect($environment);

            return redirect()->to(route('admin.settings.edit').'#settings-payments')
                ->with('success', __('admin.tabby_webhook_'.$result));
        } catch (Throwable $exception) {
            $message = $exception->getPrevious()?->getMessage() === 'old_webhook_inaccessible'
                ? 'admin.tabby_webhook_old_inaccessible' : 'admin.tabby_webhook_registration_failed';

            return redirect()->to(route('admin.settings.edit').'#settings-payments')
                ->withErrors(['tabby_webhook_'.$environment => __($message)]);
        }
    }

    public function notifications(NotificationSettingsRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $channel = NotificationChannel::query()->firstOrNew([
            'code' => NotificationChannel::TWILIO_WHATSAPP,
        ]);
        $settings = $channel->settings ?? [];

        foreach ([
            'twilio_account_sid' => 'account_sid',
            'twilio_auth_token' => 'auth_token',
        ] as $field => $setting) {
            if (filled($validated[$field] ?? null)) {
                $settings[$setting] = trim($validated[$field]);
            }
        }

        foreach ([
            'twilio_whatsapp_from' => 'from',
            'twilio_admin_whatsapp_to' => 'to',
            'twilio_content_sid' => 'content_sid',
            'twilio_failed_content_sid' => 'failed_content_sid',
        ] as $field => $setting) {
            $value = trim((string) ($validated[$field] ?? ''));
            if ($value === '') {
                unset($settings[$setting]);
            } else {
                $settings[$setting] = $value;
            }
        }

        $channel->fill([
            'is_active' => $request->boolean('twilio_whatsapp_enabled'),
            'settings' => $settings,
        ])->save();

        return back()->with('success', __('admin.saved'));
    }

    public function mail(MailSettingsRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $channel = NotificationChannel::query()->firstOrNew([
            'code' => NotificationChannel::SMTP_MAIL,
        ]);
        $settings = $channel->settings ?? [];

        foreach ([
            'smtp_host' => 'host',
            'smtp_port' => 'port',
            'smtp_username' => 'username',
            'smtp_encryption' => 'encryption',
            'smtp_from_address' => 'from_address',
            'smtp_from_name' => 'from_name',
        ] as $field => $setting) {
            if (array_key_exists($field, $validated)) {
                $settings[$setting] = $validated[$field];
            }
        }

        if (filled($validated['smtp_password'] ?? null)) {
            $settings['password'] = $validated['smtp_password'];
        }

        $channel->fill([
            'is_active' => $request->boolean('smtp_enabled'),
            'settings' => $settings,
        ])->save();

        return back()->with('success', __('admin.saved'));
    }

    private function maskSecret(mixed $secret): ?string
    {
        if (! is_string($secret) || $secret === '') {
            return null;
        }

        return str_repeat('*', 14).mb_substr($secret, -6);
    }

    private function bnplConfiguration(?PaymentMethod $method, string $provider, string $currency): array
    {
        $settings = $method?->settings ?? [];
        $service = $provider === 'tabby' ? app(TabbyService::class) : app(TamaraService::class);
        $secrets = $provider === 'tabby' ? ['secret_key', 'webhook_secret', 'public_key'] : ['api_token', 'notification_token'];
        $masked = [];
        foreach (['test', 'live'] as $environment) {
            foreach ($secrets as $secret) {
                $field = "{$environment}_{$secret}";
                $masked[$field.'_masked'] = $this->maskSecret($settings[$field] ?? null);
            }
        }

        return $masked + [
            'enabled' => (bool) $method?->is_active,
            'show_on_home' => ($settings['show_on_home'] ?? true) === true,
            'show_in_quick_product_popup' => ($settings['show_in_quick_product_popup'] ?? true) === true,
            'environment' => $method?->is_live ? 'live' : 'test',
            'merchant_code' => $settings['merchant_code'] ?? '',
            'min_amount' => $settings['min_amount'] ?? '',
            'max_amount' => $settings['max_amount'] ?? '',
            'payment_fee_percentage' => $settings['payment_fee_percentage'] ?? 0,
            'checkout_available' => $service->availabilityFor($currency, $method)['available'],
            'webhook_status' => $provider === 'tabby' && $method ? [
                'test' => app(TabbyWebhookRegistration::class)->status($method, 'test'),
                'live' => app(TabbyWebhookRegistration::class)->status($method, 'live'),
            ] : [],
        ];
    }

    private function withStorefrontVisibility(array $settings, PaymentSettingsRequest $request, string $provider): array
    {
        foreach (['show_on_home', 'show_in_quick_product_popup'] as $key) {
            $settings[$key] = $request->boolean($provider.'_'.$key);
        }

        return $settings;
    }

    private function group(string $key): string
    {
        return match (true) {
            str_starts_with($key, 'hero_') => 'homepage',
            str_starts_with($key, 'announcement_text_') => 'announcement',
            in_array($key, ['facebook', 'instagram', 'tiktok'], true) => 'social',
            str_starts_with($key, 'default_meta_') => 'seo',
            str_contains($key, 'shipping') => 'shipping',
            in_array($key, ['phone', 'whatsapp', 'email', 'address'], true) => 'contact',
            default => 'general',
        };
    }
}
