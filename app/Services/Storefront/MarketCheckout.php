<?php

namespace App\Services\Storefront;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Phase 7 is a non-production delivery review, never authority from IP, phone prefix or map. */
final class MarketCheckout
{
    public static function enabled(): bool
    {
        return MarketPreview::publicCatalogEnabled()
            || (MarketCart::enabled() && config('storefront_country.checkout_preview') === true);
    }

    /** Transitional UAE COD uses the original checkout writer; both switches must permit it. */
    private function legacyCodAllowed(Request $r, ?string $code): bool
    {
        if ($code !== 'AE' || ! self::enabled() || ! MarketPreview::previewEnabled() || MarketOrderWriter::enabled()) {
            return false;
        }
        if ($r->attributes->has('storefront_legacy_cod_allowed')) {
            return $r->attributes->get('storefront_legacy_cod_allowed') === true;
        }
        $context = MarketPreview::current($r);
        // A country-specific encrypted policy must use the full order writer, not the legacy
        // bridge. Only the precomputed presence bit is read while collecting delivery details.
        $country = $context['country'] ?? null;
        $ok = $country && $country->code === 'AE' && !$country->has_country_settings
            && (bool)\App\Models\PaymentMethod::where('code','cod')->value('is_active');
        $r->attributes->set('storefront_legacy_cod_allowed', (bool)$ok);
        return (bool)$ok;
    }

    public function data(Request $r, array $draft = [], bool $reviewed = false): array
    {
        $m = MarketPreview::current($r);
        $meta = DeliveryDetails::countries();
        $markets = [];
        foreach ($m['choices'] as $choice) {
            $code = $choice['code'];
            if (isset($meta[$code])) {
                $markets[$code] = $meta[$code] + ['code' => $code, 'currency' => $choice['currency']];
            }
        }
        $confirmed = $m['source'] === 'saved' && $m['code'] !== null && $r->session()->get('storefront.delivery_confirmed') === $m['code'];
        $q = app(MarketCart::class)->state($r);
        $draft += ['delivery_country'=>$m['code'], 'contact_country'=>$m['code'], 'phone'=>'',
            'city'=>$confirmed ? ($q['city'] ?? '') : '', 'area'=>'', 'address'=>'', 'postal_code'=>'',
            'latitude'=>null, 'longitude'=>null, 'location_country'=>null, 'location_confirmed'=>false];
        return ['marketCheckoutPreview'=>true,'marketOrderPreview'=>MarketOrderWriter::enabled(),'marketPaymentPreview'=>MarketPayments::enabled(),'deliveryPaymentChoices'=>[], 'delivery'=>$draft, 'deliveryMarkets'=>$markets, 'contactMarkets'=>$meta,
            'deliveryConfirmed'=>$confirmed, 'deliveryReviewed'=>$reviewed, 'deliveryMapsUrl'=>$draft['maps_url'] ?? null,
            'legacyDeliveryCod'=>$this->legacyCodAllowed($r,$m['code']), 'deliveryCanTestCod'=>false, 'deliveryOrderKey'=>null, 'deliveryOrderAddress'=>null] + MarketPreview::viewData($r);
    }

    /** Avoid old-input flashes or session drafts containing contact/address/GPS. */
    public function displayDraft(array $body): array
    {
        $draft = [];
        foreach (['contact_country'=>2, 'phone'=>40,'note'=>1500,'city'=>120,'area'=>160,'address'=>1000,'postal_code'=>32,
            'latitude'=>28,'longitude'=>28, 'location_country'=>2, 'location_confirmed'=>1] as $key=>$limit) {
            $v = $body[$key] ?? null;
            if (is_scalar($v) && mb_strlen((string)$v) <= $limit) {
                $draft[$key] = (string)$v;
            }
        }
        return $draft;
    }

    public function select(Request $r, string $code): void
    {
        $s = $r->session();
        $m = MarketPreview::current($r);
        if ($m['code'] !== $code || ($s->has('storefront.delivery_confirmed') && $s->get('storefront.delivery_confirmed') !== $code)) {
            app(MarketCart::class)->switchMarket($r);
        } else {
            $s->increment('storefront.cart_version');
        }
        $s->forget(['storefront.delivery_has_draft','storefront.delivery_review','storefront.stage_order_pending']);
        $s->put(StoreCountryContext::SESSION_KEY, $code);
        $s->put('storefront.delivery_confirmed', $code);
        foreach (['market_preview_context','market_cart_quote','market_cart_base_revision','market_city_estimate','storefront_data'] as $attribute) {
            $r->attributes->remove($attribute);
        }
    }

    public function reviewed(Request $r, array $details): array
    {
        $m = MarketPreview::current($r);
        $cart = app(MarketCart::class);
        // The accepted price snapshot is exactly the one rendered; no session changes for a stale/unpriced line.
        $cart->acceptReviewedCity($r, $m['code'], $details['city']);
        $r->session()->forget('storefront.delivery_review');
        $r->session()->put('storefront.delivery_has_draft', true);
        $d = $this->data($r, $details, true);
        $q = $d['marketCartQuote'];
        if (MarketOrderWriter::enabled()) {
            return array_replace($d, app(MarketOrderReview::class)->offer($r,$details,$q));
        }
        // Legacy schema/form accepts UAE mobile numbers only. A foreign contact is valid for review, never rewritten.
        $area = $details['area'] ?? '';
        $orderAddress = $area === '' ? $details['address'] : ($area."\n".$details['address']);
        if ($this->legacyCodAllowed($r,$m['code']) && mb_strlen($orderAddress) <= 1000 && $m['can_buy'] && $details['contact_country'] === 'AE' && preg_match('/^\+9715[024568]\d{7}$/D', $details['phone'])
            && $cart->legacyCodMatches($r, $q)) {
            $key = (string)Str::uuid();
            $s = $r->session();
            $s->put('storefront.delivery_review', ['key'=>$key, 'revision'=>$q['revision'],
                'proof'=>$this->proof(array_replace($details,['address'=>$orderAddress])), 'until'=>now()->addMinutes(10)->timestamp]);
            $d['deliveryCanTestCod'] = true;
            $d['deliveryOrderKey'] = $key;
            $d['deliveryOrderAddress'] = $orderAddress;
        }
        return $d;
    }

    private function proof(array $body): string
    {
        // Short-lived, keyed binding only. No phone, street, coordinates, email or Maps link in the session.
        $parts = [];
        foreach (['phone','city','address','postal_code','note'] as $field) {
            $v = $body[$field] ?? '';
            // Browser form submissions can represent line breaks as CRLF even after server normalization.
            $parts[] = is_string($v) ? trim(str_replace(["\r\n","\r"],"\n",$v)) : '';
        }
        return hash_hmac('sha256', serialize($parts), (string)config('app.key'));
    }

    public function allowsTestOrder(Request $r): bool
    {
        // Never use the legacy unmarked /checkout submit as a shortcut around the Phase 8 snapshot writer.
        if (MarketOrderWriter::enabled() || !$this->legacyCodAllowed($r,'AE')) { return false; }
        $body = $r->isJson() ? $r->json()->all() : $r->request->all();
        if (array_diff(array_keys($body), ['_token','storefront_market','cart_revision','idempotency_key','phone',
              'city','address','postal_code','note','payment_method']) || $r->session()->get('storefront.delivery_confirmed') !== 'AE'
            || ($body['payment_method'] ?? null) !== 'cod' || ($body['storefront_market'] ?? null) !== 'AE') {
            return false;
        }
        $review = $r->session()->get('storefront.delivery_review');
        return is_array($review) && ($review['until'] ?? 0) > now()->timestamp
            && ($review['key'] ?? null) === ($body['idempotency_key'] ?? null)
            && is_string($review['revision'] ?? null) && $review['revision'] === ($body['cart_revision'] ?? null)
            && is_string($review['proof'] ?? null) && hash_equals($review['proof'], $this->proof($body));
    }
}
