<?php

namespace Tests\Feature;

use App\Services\Payments\HostedMarketGateway;
use DomainException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class HostedMarketWebhookTest extends TestCase
{
    private const SECRET_OM = 'test-only-oman-webhook-secret';
    private const SECRET_QA = 'test-only-qatar-webhook-secret';
    private const PATH = '/payments/market/myfatoorah/webhook/';
    private const CANONICAL = 'Invoice.Id=1234,Invoice.Status=PAID,Transaction.Status=SUCCESS,Transaction.PaymentId=0070654,Invoice.ExternalIdentifier=STG-TEST-17';
    private object $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['app.multi_country'=>true, 'storefront_country.catalog_preview'=>true, 'storefront_country.cart_preview'=>true,
            'storefront_country.checkout_preview'=>true, 'storefront_country.order_preview'=>true, 'storefront_country.payment_preview'=>true,
            'market_hosted.enabled'=>true, 'market_hosted.origin'=>'https://merchant.example.test',
            'market_hosted.accounts'=>[
                'OM'=>['api_key'=>'not-an-actual-api-key-for-oman','webhook_secret'=>self::SECRET_OM],
                'QA'=>['api_key'=>'not-an-actual-api-key-for-qatar','webhook_secret'=>self::SECRET_QA],
                'AE'=>['api_key'=>'not-an-actual-api-key-for-emirates','webhook_secret'=>'test-only-emirates-webhook-secret'],
            ],
        ]);
        $this->gateway = new class {
            public array $calls = [];
            public bool $notReady = false;
            public function signal(string $country, string $invoice, string $payment, string $ref, ?string $signedStatus = null): void
            {
                $this->calls[] = [$country,$invoice,$payment,$ref,$signedStatus];
                if ($this->notReady) { throw new DomainException('Fixture: invoice not yet bound'); }
            }
        };
        app()->instance(HostedMarketGateway::class, $this->gateway);
    }

    private function event(string $region = 'OMN'): array
    {
        return ['Event'=>['Code'=>1, 'Name'=>'PAYMENT_STATUS_CHANGED', 'CountryIsoCode'=>$region],
            'Data'=>['Invoice'=>['Id'=>'1234','Status'=>'PAID','ExternalIdentifier'=>'STG-TEST-17'],
                'Transaction'=>['PaymentId'=>'0070654','Status'=>'SUCCESS']]];
    }

    private function signature(string $key = self::SECRET_OM): array
    {
        return ['MyFatoorah-Signature'=>base64_encode(hash_hmac('sha256', self::CANONICAL, $key, true))];
    }

    public function test_v2_uses_a_stateless_country_bound_route_and_coalesces_retries(): void
    {
        $route = Route::getRoutes()->getByName('payments.market.myfatoorah.webhook');
        $this->assertNotContains('web', $route->gatherMiddleware());
        $this->assertNotContains(\Illuminate\Session\Middleware\StartSession::class, app('router')->gatherRouteMiddleware($route));
        $this->assertNotContains(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, app('router')->gatherRouteMiddleware($route));
        $payload = $this->event();
        $payload['Data']['Amount'] = ['PayCurrency'=>'OMR','ValueInPayCurrency'=>'1.234'];
        foreach ([1,2] as $_) {
            $r = $this->postJson(self::PATH.'OM', $payload, $this->signature())->assertOk();
            $this->assertSame([], $r->headers->getCookies());
        }
        $this->postJson(self::PATH.'QA', $this->event('QAT'), $this->signature(self::SECRET_QA))->assertOk();
        $this->postJson(self::PATH.'AE', $this->event('ARE'), $this->signature('test-only-emirates-webhook-secret'))->assertOk();
        $this->assertSame([['OM','1234','0070654','STG-TEST-17','SUCCESS'],['QA','1234','0070654','STG-TEST-17','SUCCESS'],
            ['AE','1234','0070654','STG-TEST-17','SUCCESS']], $this->gateway->calls);
        Http::assertNothingSent();
    }

    public function test_invalid_or_unsigned_payloads_never_reach_the_gateway(): void
    {
        $this->postJson(self::PATH.'OM', $this->event())->assertUnauthorized();
        $this->postJson(self::PATH.'OM', $this->event('QAT'), $this->signature())->assertBadRequest();
        $this->postJson(self::PATH.'OM', $this->event(), $this->signature(self::SECRET_QA))->assertUnauthorized();
        $changed = $this->event();
        $changed['Data']['Invoice']['ExternalIdentifier'] = 'STG-OTHER';
        $this->postJson(self::PATH.'OM', $changed, $this->signature())->assertUnauthorized();
        $other = $this->event(); $other['Event']['Name'] = 'REFUND_STATUS_CHANGED';
        $this->postJson(self::PATH.'OM', $other, $this->signature())->assertBadRequest();
        $this->postJson(self::PATH.'XX', $this->event(), $this->signature())->assertNotFound();
        $this->assertSame([], $this->gateway->calls);
        Http::assertNothingSent();
    }

    public function test_unbound_invoice_is_retryable_and_not_poisoned_by_an_early_delivery(): void
    {
        $this->gateway->notReady = true;
        $this->postJson(self::PATH.'OM', $this->event(), $this->signature())->assertServiceUnavailable()->assertHeader('Retry-After','30');
        $this->gateway->notReady = false;
        $this->postJson(self::PATH.'OM', $this->event(), $this->signature())->assertOk();
        $this->postJson(self::PATH.'OM', $this->event(), $this->signature())->assertOk();
        $this->assertCount(2, $this->gateway->calls);
        Http::assertNothingSent();
    }

    public function test_disabled_and_production_paths_never_invoke_the_gateway(): void
    {
        config(['market_hosted.enabled'=>false]);
        $this->postJson(self::PATH.'OM', $this->event(), $this->signature())->assertNotFound();
        config(['market_hosted.enabled'=>true]);
        $this->app['env'] = 'production';
        $this->postJson(self::PATH.'OM', $this->event(), $this->signature())->assertNotFound();
        $this->assertSame([], $this->gateway->calls);
        Http::assertNothingSent();
    }
}
