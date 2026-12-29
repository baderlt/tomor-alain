<?php

namespace App\Http\Controllers;

use App\Services\Storefront\DeliveryDetails;
use App\Services\Storefront\MarketCheckout;
use App\Services\Storefront\MarketPreview;
use App\Services\Storefront\StoreCountryContext;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Support\MessageBag;
use Symfony\Component\HttpFoundation\Response;

final class MarketDeliveryController
{
    public function location(Request $r, DeliveryDetails $delivery): Response
    {
        $headers = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow'];
        if (! MarketCheckout::enabled() || MarketPreview::publicCatalogEnabled()) {
            return response()->json([], 404, $headers);
        }

        $body = $r->json()->all();
        if (! $r->isJson() || $r->getQueryString() !== null || $r->allFiles() !== []
            || count($body) !== 2 || ! isset($body['latitude'], $body['longitude'])
            || ! is_scalar($body['latitude']) || ! is_scalar($body['longitude'])) {
            return response()->json([], 422, $headers);
        }

        $market = MarketPreview::current($r)['code'];
        $suggestion = $market === null ? null : $delivery->addressSuggestion($body['latitude'], $body['longitude'], $market);

        return response()->json(['suggestion' => $suggestion], 200, $headers);
    }

    public function resume(): Response
    {
        abort_unless(MarketCheckout::enabled(), 404);

        return to_route('checkout.create')->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function refresh(Request $r, MarketCheckout $checkout): Response
    {
        abort_unless(MarketCheckout::enabled(), 404);
        $body = $r->request->all();
        abort_if($r->getQueryString() !== null || $r->allFiles() !== []
            || array_diff(array_keys($body), ['_token', 'delivery_country', 'contact_country', 'phone', 'note',
                'city', 'address', 'area', 'postal_code', 'latitude', 'longitude', 'payment_method'])
            || collect($body)->contains(fn ($value) => $value !== null && (! is_string($value) || strlen($value) > 6000)), 422);

        return $this->refreshedCheckout($r, $checkout, $body);
    }

    public function refreshedCheckout(Request $r, MarketCheckout $checkout, array $body): Response
    {
        $draft = $checkout->displayDraft($body);
        $market = MarketPreview::current($r)['code'];
        $changedCountry = ($body['delivery_country'] ?? null) !== $market;
        if ($changedCountry) {
            $draft['contact_country'] = $market;
            // The street text remains editable. A city, postal code or pin from the old destination must be chosen again.
            unset($draft['city'], $draft['postal_code'], $draft['latitude'], $draft['longitude']);
            $draft['city'] = '';
            $draft['address'] = trim(preg_replace('/^.*https:\/\/www\.google\.com\/maps\?q=-?\d+(?:\.\d+)?,-?\d+(?:\.\d+)?[ \t]*\r?$/m', '', $draft['address'] ?? ''));
        }

        return response()->view('store.market-delivery-checkout', $checkout->data($r, $draft) + [
            'deliveryRefresh' => true,
            'deliveryRefreshCountryChanged' => $changedCountry,
            'deliveryDraftPayment' => $body['payment_method'] ?? null,
        ], 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function country(Request $r, MarketCheckout $checkout): Response
    {
        $body = $r->isJson() ? $r->json()->all() : $r->request->all();
        $m = MarketPreview::current($r);
        $target = $body['country'] ?? null;
        abort_unless(is_string($target) && in_array($target, array_column($m['choices'],'code'),true), 409, __('store-market.cart_changed'));
        $draft = $checkout->displayDraft($body);
        $pin = $r->attributes->get('verified_country_switch_pin');
        if ($target !== $m['code'] || ($r->session()->has('storefront.delivery_confirmed')
            && $target !== $r->session()->get('storefront.delivery_confirmed'))) {
            $draft['contact_country'] = $target;
            unset($draft['city'],$draft['latitude'],$draft['longitude'],$draft['location_country'],$draft['location_confirmed']);
        }
        if ($pin !== null) {
            // A confirmed change starts with the selected pin and the new country's address.
            unset($draft['address'], $draft['area'], $draft['postal_code']);
            $draft['latitude'] = (string) $body['latitude'];
            $draft['longitude'] = (string) $body['longitude'];
            if ($pin['city'] !== null) {
                $draft['city'] = __('store-delivery.cities.'.$pin['city']);
            }
        }
        $checkout->select($r,$target);
        $response = $this->respond($r,$checkout->data($r,$draft));
        $response->headers->setCookie(StoreCountryContext::preferenceCookie($r, $target));

        return $response;
    }

    public function review(Request $r, MarketCheckout $checkout, DeliveryDetails $validator): Response
    {
        $body = $r->isJson() ? $r->json()->all() : $r->request->all();
        $m = MarketPreview::current($r);
        try {
            $details = $validator->normalize($body,$m['code']);
        } catch (ValidationException $e) {
            if ($r->expectsJson()) {
                return response()->json(['message'=>__('store-market.cart_changed'),'errors'=>$e->errors()],422);
            }
            $bag = new ViewErrorBag;
            $bag->put('default', new MessageBag($e->errors()));
            return response()->view('store.market-delivery-checkout',
                ['deliveryErrors'=>$e->errors(), 'errors'=>$bag] + $checkout->data($r,$checkout->displayDraft($body)),422);
        }
        try {
            return $this->respond($r, $checkout->reviewed($r,$details));
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== 409 || ! \App\Services\Storefront\MarketOrderWriter::enabled()) {
                throw $e;
            }
            $headers = ['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer','X-Robots-Tag'=>'noindex, nofollow'];
            return $r->expectsJson()
                ? response()->json(['code'=>'market_order_changed','message'=>__('store-order-preview.stale_note')],409,$headers)
                : response()->view('store.market-order-conflict',[],409,$headers);
        }
    }

    private function respond(Request $r,array $data): Response
    {
        if (! $r->expectsJson()) {
            return response()->view('store.market-delivery-checkout',$data);
        }
        $q = $data['marketCartQuote'];
        $result = ['country'=>$q['code'],'currency'=>$q['currency'],'confirmed'=>$data['deliveryConfirmed'],
            'reviewed'=>$data['deliveryReviewed'],'revision'=>$q['revision'],'cart_revision'=>$q['revision'],
            'available'=>$q['available'],'subtotal'=>$q['subtotal'],'shipping'=>$q['shipping'],'total'=>$q['total'],
            'deliveryCanTestCod'=>$data['deliveryCanTestCod']];
        if ($data['deliveryReviewed']) {
            $result['normalized_phone'] = $data['delivery']['phone'];
        }
        if ($data['marketOrderPreview'] ?? false) {
            if ($data['marketPaymentPreview'] ?? false) {
                $result['marketPaymentPreview']=true;
                $result['deliveryPaymentChoices']=$data['deliveryPaymentChoices'] ?? [];
            }
            $result['deliveryCanStageOrder'] = $data['deliveryCanStageOrder'] ?? false;
            if ($result['deliveryCanStageOrder']) {
                $result['deliveryStageKey']=$data['deliveryStageKey'];
                $result['deliveryStageToken']=$data['deliveryStageToken'];
                $result['deliveryStageAmounts']=$data['deliveryStageAmounts'];
            }
        }
        if ($data['deliveryCanTestCod']) {
            $result['deliveryOrderKey'] = $data['deliveryOrderKey'];
        }
        return response()->json($result);
    }
}
