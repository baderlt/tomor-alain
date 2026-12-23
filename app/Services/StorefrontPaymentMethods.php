<?php

namespace App\Services;

use App\Models\PaymentMethod;
use Illuminate\Support\Collection;

class StorefrontPaymentMethods
{
    public function active(): Collection
    {
        return $this->present(PaymentMethod::activeCheckoutMethods());
    }

    public function market(array $market): Collection
    {
        if (! Storefront\MarketOrderWriter::enabled() || empty($market['marketCode'])) {
            return collect();
        }
        $methods = app(Storefront\MarketOrderReview::class)->availableMethods(
            $market['marketCode'], ! empty($market['marketCartQuote']['count']) ? $market['marketCartQuote']['total'] : null
        );

        return $this->present(collect($methods)->map(fn ($code) => new PaymentMethod(['code' => $code])));
    }

    private function present(Collection $methods): Collection
    {
        return $methods->map(function (PaymentMethod $method) {
            $code = $method->code;
            $logo = match ($code) {
                'myfatoorah' => 'myfatoorah-logo-white.png',
                'tabby' => 'tabby-wordmark.svg',
                'tamara' => 'tamara-wordmark-'.(app()->getLocale() === 'ar' ? 'ar' : 'en').'.svg',
                default => null,
            };

            return [
                'code' => $code,
                'name' => $code === 'myfatoorah' ? 'MyFatoorah' : __('store.payment_methods.'.$code.'.name'),
                'title' => __('store.payment_info.'.$code.'.title'),
                'description' => __('store.payment_info.'.$code.'.short'),
                'benefits' => collect(__('store.payment_info.'.$code.'.benefits'))->zip(match ($code) {
                    'cod' => ['truck', 'shield'],
                    'myfatoorah' => ['shield', 'credit-card'],
                    default => ['credit-card', 'check'],
                })->map(fn ($pair) => ['text' => $pair[0], 'icon' => $pair[1]])->all(),
                'flow' => __('store.payment_info.'.$code.'.flow'),
                'steps' => __('store.payment_info.'.$code.'.steps'),
                'note' => __('store.payment_info.'.$code.'.note'),
                'logo' => $logo ? asset('images/payments/'.$logo) : null,
                'footer_logo' => in_array($code, ['tabby', 'tamara'], true) ? asset('images/payments/'.$code.'-footer.svg') : null,
                'logo_size' => match ($code) {
                    'myfatoorah' => [300, 43],
                    'tabby' => [165, 48],
                    'tamara' => app()->getLocale() === 'ar' ? [417, 123] : [545, 107],
                    default => null,
                },
                'show_on_home' => ($method->settings['show_on_home'] ?? true) === true,
                'show_in_quick_product_popup' => ($method->settings['show_in_quick_product_popup'] ?? true) === true,
            ];
        });
    }

    public function home(?Collection $active = null): Collection
    {
        return ($active ?? $this->active())->filter(fn ($method) => $method['show_on_home'])->values();
    }

    public function quickPopup(?Collection $active = null): Collection
    {
        return ($active ?? $this->active())->filter(fn ($method) => $method['show_in_quick_product_popup'])->values();
    }
}
