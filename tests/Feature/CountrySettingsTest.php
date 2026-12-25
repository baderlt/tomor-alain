<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\NotificationChannel;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Notifications\MarketWhatsAppPayload;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CountrySettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed(DatabaseSeeder::class);
    }

    private function admin(): void
    {
        $this->actingAs(User::where('is_admin', true)->firstOrFail());
    }

    private function payload(array $changes = []): array
    {
        return $changes + [
            'is_active' => '1', 'shipping_fee' => '25.50', 'free_shipping_threshold' => '250',
            'free_shipping_cities' => "الدوحة، الريان\nالدوحة", 'exchange_rate' => '0.99871234',
            'twilio_to' => '+97455123456', 'cod_enabled' => '1', 'myfatoorah_enabled' => '1',
            'myfatoorah_environment' => 'live',
            'country_credentials' => ['live_api_key' => 'private-qa-key', 'live_webhook_secret' => 'private-qa-webhook'],
        ];
    }

    public function test_only_admin_can_manage_the_three_supported_countries(): void
    {
        $this->get(route('admin.countries.edit'))->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->get(route('admin.countries.edit', 'QA'))->assertForbidden();
        $this->put(route('admin.countries.update', 'QA'), $this->payload())->assertForbidden();
        $this->admin();
        $this->get('/admin/settings/countries/SA')->assertNotFound();
        $this->put('/admin/settings/countries/SA', $this->payload())->assertNotFound();
        $this->assertFalse(Country::findOrFail('QA')->is_active);
    }

    public function test_translated_admin_pages_show_local_currency_and_controls(): void
    {
        $this->admin();
        foreach (['ar' => 'rtl', 'fr' => 'ltr', 'en' => 'ltr'] as $locale => $dir) {
            $this->withSession(['locale' => $locale])->get(route('admin.countries.edit', 'OM'))
                ->assertOk()->assertSee('dir="'.$dir.'"', false)->assertSee(__('admin.countries.OM'))
                ->assertSee('OMR')->assertSee('OMN')->assertSee('step="0.001"', false)
                ->assertSee(__('admin.country_offline'))->assertDontSee('name="tabby_enabled"', false)
                ->assertDontSee('admin.country_')->assertDontSee('admin.countries.');
        }
        $this->get(route('admin.settings.edit'))->assertOk()->assertSee(route('admin.countries.edit'), false);
    }

    public function test_admin_can_replace_a_country_whatsapp_recipient_with_consent(): void
    {
        $this->admin();
        config([
            'app.multi_country' => true,
            'storefront_country.catalog_preview' => true,
            'storefront_country.cart_preview' => true,
            'storefront_country.checkout_preview' => true,
            'storefront_country.order_preview' => true,
            'storefront_country.notification_preview' => true,
            'market_twilio.enabled' => true,
            'market_twilio.recipients' => ['AE' => '+971501234561', 'QA' => '+97433123452', 'OM' => '+96892123453'],
        ]);
        $stored = '+97455123456';
        $replacement = '+97455123459';
        $initial = config('market_twilio.recipients.QA');
        $initialRevision = MarketWhatsAppPayload::recipientFingerprint('QA', $initial);
        $country = Country::findOrFail('QA');
        $country->forceFill(['checkout_settings' => ['twilio_to' => $stored, 'twilio_enabled' => false]])->save();

        foreach (config('market_twilio.recipients') as $code => $recipient) {
            $this->get(route('admin.countries.edit', $code))->assertOk()
                ->assertSee('type="tel" dir="ltr" id="market-approved-recipient" name="twilio_approved_to" value="'.$recipient.'"', false)
                ->assertSee('name="twilio_recipient_revision" value="'.MarketWhatsAppPayload::recipientFingerprint($code, $recipient).'"', false)
                ->assertSee('name="twilio_recipient_consent"', false)
                ->assertDontSee('readonly data-approved-whatsapp-recipient', false)->assertDontSee('name="twilio_to"', false)
                ->assertSee($recipient)->assertDontSee($stored);
        }
        $this->get(route('admin.countries.edit', 'QA'))->assertSee(__('market-notification-preview.approved_recipient_paused'));
        $this->put(route('admin.countries.update', 'QA'), $this->payload(['twilio_to' => $replacement]))
            ->assertSessionHasErrors('twilio_to')->assertSessionMissing('_old_input.twilio_to');
        $payload = $this->payload(['shipping_fee' => '12']);
        unset($payload['twilio_to']);
        $qatarUpdate = route('admin.countries.update', 'QA');
        $form = $payload + ['twilio_recipient_revision' => $initialRevision];
        $this->put($qatarUpdate, $form + ['twilio_approved_to' => $initial])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('twilio_approved_to', $country->fresh()->checkout_settings);
        $this->put($qatarUpdate, $form + ['twilio_approved_to' => $replacement])
            ->assertSessionHasErrors('twilio_recipient_consent')->assertSessionMissing('_old_input.twilio_approved_to');
        $this->put($qatarUpdate, $form + ['twilio_approved_to' => '+96892123453', 'twilio_recipient_consent' => '1'])
            ->assertSessionHasErrors('twilio_approved_to')->assertSessionMissing('_old_input.twilio_recipient_consent');
        $this->assertArrayNotHasKey('twilio_approved_to', $country->fresh()->checkout_settings);
        $this->put($qatarUpdate, $form + ['twilio_approved_to' => $replacement, 'twilio_recipient_consent' => '1'])
            ->assertRedirect(route('admin.countries.edit', 'QA'))->assertSessionHasNoErrors();
        $this->put($qatarUpdate, $form + ['twilio_approved_to' => $initial])->assertSessionHasNoErrors();
        $this->put($qatarUpdate, $form + ['twilio_approved_to' => $stored, 'twilio_recipient_consent' => '1'])
            ->assertSessionHasErrors('twilio_approved_to')->assertSessionMissing('_old_input.twilio_recipient_revision');
        $updatedForm = $payload + ['twilio_recipient_revision' => MarketWhatsAppPayload::recipientFingerprint('QA', $replacement)];
        $this->put($qatarUpdate, $updatedForm + ['twilio_approved_to' => $replacement])->assertSessionHasNoErrors();
        $this->put($qatarUpdate, $updatedForm + ['twilio_approved_to' => ''])->assertSessionHasNoErrors();
        $this->assertSame('12.000', $country->fresh()->shipping_fee);
        $this->assertSame($stored, $country->fresh()->checkout_settings['twilio_to']);
        $this->assertSame($replacement, $country->fresh()->checkout_settings['twilio_approved_to']);
        $this->assertStringNotContainsString($replacement, $country->fresh()->getRawOriginal('checkout_settings'));
        $this->assertFalse($country->fresh()->checkout_settings['twilio_enabled']);

        config(['market_twilio.recipients.QA' => '+96892123453']);
        foreach (['ar', 'fr', 'en'] as $locale) {
            $this->withSession(['locale' => $locale])->get(route('admin.countries.edit', 'QA'))->assertOk()
                ->assertSee($replacement)->assertSee(__('market-notification-preview.recipient_consent', [], $locale))
                ->assertDontSee('+96892123453');
        }
        foreach (['AE', 'OM'] as $code) {
            $this->get(route('admin.countries.edit', $code))->assertSee(config('market_twilio.recipients.'.$code))
                ->assertDontSee($replacement);
        }
        config(['market_twilio.enabled' => false]);
        $this->get(route('admin.countries.edit', 'QA'))->assertSee('name="twilio_to"', false)->assertSee($stored)
            ->assertDontSee('name="twilio_approved_to"', false)->assertDontSee($replacement);
        $this->put($qatarUpdate, $payload + ['twilio_to' => $stored, 'twilio_approved_to' => '+97455123455'])
            ->assertSessionHasErrors('twilio_approved_to');
        Http::assertNothingSent();
    }

    public function test_prices_payment_and_notifications_are_isolated_and_secrets_stay_private(): void
    {
        $this->admin();
        $this->put(route('admin.countries.update', 'QA'), $this->payload([
            'currency' => 'USD', 'phone_prefix' => '+1', 'code' => 'AE', 'region' => 'ARE',
        ]))->assertRedirect(route('admin.countries.edit', 'QA'))->assertSessionHasNoErrors();
        $qa = Country::findOrFail('QA');
        $this->assertTrue($qa->is_active);
        $this->assertSame('QAR', $qa->currency);
        $this->assertSame('+974', $qa->phone_prefix);
        $this->assertSame('0.99871234', $qa->exchange_rate);
        $this->assertSame(['الدوحة', 'الريان'], $qa->free_shipping_cities);
        $this->assertSame('+97455123456', $qa->checkout_settings['twilio_to']);
        $this->assertArrayNotHasKey('checkout_settings', $qa->toArray());
        $raw = DB::table('countries')->where('code', 'QA')->value('checkout_settings');
        foreach (['private-qa-key', 'private-qa-webhook', '+97455123456'] as $private) {
            $this->assertStringNotContainsString($private, $raw);
        }
        $this->get(route('admin.countries.edit', 'QA'))->assertOk()
            ->assertDontSee('private-qa-key')->assertDontSee('private-qa-webhook')->assertSee('+97455123456');
        $this->put(route('admin.countries.update', 'QA'), $this->payload([
            'country_credentials' => ['live_api_key' => '', 'live_webhook_secret' => ''],
            'shipping_fee' => '0', 'cod_enabled' => '0',
        ]))->assertSessionHasNoErrors();
        $this->assertSame($qa->checkout_settings['credentials'], $qa->fresh()->checkout_settings['credentials']);
        $this->assertFalse($qa->fresh()->checkout_settings['cod_enabled']);
        $this->assertSame('0.000', $qa->fresh()->shipping_fee);
        $this->assertNull(Country::findOrFail('OM')->checkout_settings);
        $this->assertNull(Country::findOrFail('AE')->checkout_settings);
        $this->assertFalse(config('app.multi_country'));
        Http::assertNothingSent();
    }

    public function test_uae_defaults_do_not_write_back_to_existing_store_configuration(): void
    {
        $this->admin();
        Setting::where('key', 'currency_code')->firstOrFail()->update(['value' => 'AED']);
        PaymentMethod::updateOrCreate(['code' => 'tabby'], [
            'name' => 'Tabby', 'is_active' => true, 'is_live' => false,
            'settings' => ['merchant_code' => 'fixture', 'test_secret_key' => 'sk_test_fixture',
                'test_webhook_secret' => 'fixture-hook', 'min_amount' => 1, 'max_amount' => 100],
        ]);
        Setting::updateOrCreate(['key' => 'shipping_fee'], ['value' => '34.50', 'group' => 'shipping']);
        $method = PaymentMethod::where('code', 'myfatoorah')->firstOrFail();
        $method->update(['is_active' => true, 'settings' => ['region' => 'ARE', 'test_api_key' => 'legacy-key']]);
        $channel = NotificationChannel::where('code', NotificationChannel::TWILIO_WHATSAPP)->firstOrFail();
        $channel->update(['settings' => ['to' => 'whatsapp:+971501234567']]);
        $this->get(route('admin.countries.edit'))->assertOk()->assertSee('34.50')->assertSee('+971501234567')
            ->assertDontSee('legacy-key')->assertSee('name="tabby_enabled"', false);
        $this->put(route('admin.countries.update', 'AE'), $this->payload([
            'exchange_rate' => '', 'twilio_to' => '+971509999999', 'country_credentials' => [],
            'myfatoorah_environment' => 'test', 'shipping_fee' => '10', 'tabby_enabled' => '1',
        ]))->assertSessionHasNoErrors();
        $uae = Country::findOrFail('AE');
        $this->assertSame('legacy-key', $uae->checkout_settings['credentials']['test_api_key']);
        $this->assertTrue($uae->checkout_settings['tabby_enabled']);
        $this->assertSame('10.000', $uae->shipping_fee);
        $this->assertSame('34.50', Setting::valueOf('shipping_fee'));
        $this->assertSame($channel->settings, $channel->fresh()->settings);
        $this->assertSame($method->settings, $method->fresh()->settings);
        $this->put(route('admin.countries.update', 'AE'), $this->payload(['is_active' => '0']))
            ->assertSessionHasErrors(['is_active', 'exchange_rate']);
        $this->assertTrue($uae->fresh()->is_active);
    }

    public function test_activation_and_credentials_are_validated_without_flashing_secrets(): void
    {
        $this->admin();
        $url = route('admin.countries.update', 'QA');
        $this->put($url, $this->payload([
            'shipping_fee' => '3.999', 'free_shipping_threshold' => '-1', 'twilio_to' => '+96891234567',
            'exchange_rate' => '0', 'tamara_enabled' => '1',
        ]))->assertSessionHasErrors(['shipping_fee', 'free_shipping_threshold', 'twilio_to', 'exchange_rate', 'tamara_enabled'])
            ->assertSessionMissing('_old_input.country_credentials');
        $this->put($url, $this->payload(['cod_enabled' => '0', 'myfatoorah_enabled' => '0']))->assertSessionHasErrors('cod_enabled');
        $this->put($url, $this->payload(['country_credentials' => ['test_api_key' => 'private-test']]))
            ->assertSessionHasErrors(['country_credentials.live_api_key', 'country_credentials.live_webhook_secret'])
            ->assertSessionMissing('_old_input.country_credentials');
        $this->assertNull(Country::findOrFail('QA')->checkout_settings);
    }

    public function test_each_market_can_activate_cod_only_or_a_configured_gateway_but_not_an_invalid_combination(): void
    {
        $this->admin();
        foreach (['AE' => '+971501234567', 'QA' => '+97455123456', 'OM' => '+96891234567'] as $country => $number) {
            $url = route('admin.countries.update', $country);
            $base = $this->payload(['twilio_to' => $number, 'exchange_rate' => null, 'country_credentials' => []]);
            $cod = ['myfatoorah_enabled' => '0', 'cod_enabled' => '1'] + $base;
            unset($cod['myfatoorah_environment']);
            $this->put($url, $cod)->assertRedirect(route('admin.countries.edit', $country))->assertSessionHasNoErrors();
            $market = Country::findOrFail($country);
            $this->assertTrue($market->is_active);
            $this->assertTrue($market->checkout_settings['cod_enabled']);
            $this->assertFalse($market->checkout_settings['myfatoorah_enabled']);

            $this->put($url, ['cod_enabled' => '0'] + $cod)->assertSessionHasErrors('cod_enabled');
            // COD must not hide an invalid electronic method that is also enabled.
            $this->put($url, $base)->assertSessionHasErrors(['country_credentials.live_api_key', 'country_credentials.live_webhook_secret']);
            $this->assertSame($market->checkout_settings, $market->fresh()->checkout_settings);

            $online = ['cod_enabled' => '0', 'country_credentials' => [
                'live_api_key' => 'fixture-key-'.$country, 'live_webhook_secret' => 'fixture-hook-'.$country,
            ]] + $base;
            $this->put($url, $online)->assertSessionHasNoErrors();
            $this->assertFalse($market->fresh()->checkout_settings['cod_enabled']);
            $this->assertTrue($market->fresh()->checkout_settings['myfatoorah_enabled']);
            $this->put($url, $cod)->assertSessionHasNoErrors();
            $this->assertSame($online['country_credentials']['live_api_key'], $market->fresh()->checkout_settings['credentials']['live_api_key']);
            $this->assertSame($online['country_credentials']['live_webhook_secret'], $market->fresh()->checkout_settings['credentials']['live_webhook_secret']);
            $this->assertSame('live', $market->fresh()->checkout_settings['myfatoorah_environment']);
        }
        Http::assertNothingSent();
    }

    public function test_currency_specific_html_amounts_can_be_saved_unchanged(): void
    {
        $this->admin();
        foreach (['AE' => ['+971501234567', '12.30'], 'QA' => ['+97455123456', '25.00'], 'OM' => ['+96891234567', '999999.999']] as $code => [$phone, $fee]) {
            $url = route('admin.countries.update', $code);
            $data = $this->payload(['twilio_to' => $phone, 'shipping_fee' => $fee, 'free_shipping_threshold' => $fee,
                'exchange_rate' => null, 'myfatoorah_enabled' => $code === 'AE' ? '0' : '1']);
            $this->put($url, $data)->assertSessionHasNoErrors();
            $html = $this->get(route('admin.countries.edit', $code))->assertOk()->getContent();
            $dom = new \DOMDocument;
            $dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($dom);
            foreach (['shipping_fee', 'free_shipping_threshold'] as $field) {
                $value = $xpath->evaluate("string(//input[@name='$field']/@value)");
                $this->assertSame($fee, $value);
                $data[$field] = $value;
            }
            $data['country_credentials'] = [];
            $this->put($url, $data)->assertSessionHasNoErrors();
        }
        Http::assertNothingSent();
    }

    public function test_phase_two_migration_preserves_populated_phase_one_data_and_protects_saved_settings(): void
    {
        // TestCase has already proved this is an isolated SQLite :memory: connection.
        $migration = require database_path('migrations/2026_12_22_000300_add_country_checkout_settings.php');
        $migration->down();
        $order = Order::create(['number' => 'LEGACY-01', 'public_token' => str_repeat('z', 64),
            'customer_name' => 'Fixture', 'phone' => '+971501234567', 'city' => 'Dubai', 'address' => 'Fixture',
            'currency' => 'AED', 'subtotal' => '156.78', 'shipping_total' => '9.25', 'total' => '166.03']);
        $line = $order->items()->create(['product_name' => 'Fixture', 'sku' => 'FIXTURE', 'quantity' => 2,
            'unit_price' => '78.39', 'line_total' => '156.78']);
        Country::findOrFail('AE')->update(['shipping_fee' => '9.25', 'free_shipping_cities' => ['Dubai']]);
        $snapshot = fn () => [
            $order->fresh()->getRawOriginal(), $line->fresh()->getRawOriginal(),
            DB::table('settings')->orderBy('id')->get()->toJson(),
            DB::table('payment_methods')->orderBy('id')->get()->toJson(),
            DB::table('notification_channels')->orderBy('id')->get()->toJson(),
            DB::table('countries')->orderBy('code')->get(['code', 'currency', 'phone_prefix', 'shipping_fee',
                'free_shipping_threshold', 'free_shipping_cities', 'is_active', 'created_at', 'updated_at'])->toJson(),
        ];
        $before = $snapshot();
        $migration->up();
        $this->assertSame($before, $snapshot());
        $this->assertSame(3, DB::table('countries')->whereNull('checkout_settings')->whereNull('exchange_rate')->count());
        $this->admin();
        $this->put(route('admin.countries.update', 'QA'), $this->payload())->assertSessionHasNoErrors();
        $raw = Country::findOrFail('QA')->getRawOriginal();
        try {
            $migration->down();
            $this->fail('Rollback should not drop saved settings.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('settings are in use', $e->getMessage());
        }
        $this->assertSame($raw, Country::findOrFail('QA')->getRawOriginal());
        $this->assertSame(array_slice($before, 0, 5), array_slice($snapshot(), 0, 5));
    }

    public function test_uae_uses_zero_for_unset_legacy_fee_but_does_not_relabel_foreign_amounts(): void
    {
        $this->admin();
        Setting::updateOrCreate(['key' => 'shipping_fee'], ['value' => '67.89', 'group' => 'shipping']);
        $this->get(route('admin.countries.edit', 'AE'))->assertOk()->assertViewHas('legacyCurrencyMismatch', 'MAD')
            ->assertViewHas('fee', fn ($fee) => $fee === null);
        Setting::where('key', 'currency_code')->firstOrFail()->update(['value' => 'AED']);
        Setting::where('key', 'shipping_fee')->firstOrFail()->delete();
        $this->get(route('admin.countries.edit', 'AE'))->assertOk()->assertViewHas('fee', '0');
    }

    public function test_validation_preserves_active_country_and_does_not_flash_recipient_or_credentials(): void
    {
        $this->admin();
        $url = route('admin.countries.update', 'QA');
        $this->put($url, $this->payload())->assertSessionHasNoErrors();
        $raw = Country::findOrFail('QA')->getRawOriginal();
        $this->put($url, $this->payload(['myfatoorah_environment' => 'test', 'shipping_fee' => '3',
            'twilio_to' => '+97455123459', 'country_credentials' => ['live_api_key' => 'replacement-fixture']]))
            ->assertSessionHasErrors('country_credentials.test_api_key')
            ->assertSessionMissing('_old_input.country_credentials')->assertSessionMissing('_old_input.twilio_to');
        $this->assertSame($raw, Country::findOrFail('QA')->getRawOriginal());
        $this->get(route('admin.countries.edit', 'QA'))->assertSee('+97455123456')
            ->assertDontSee('+97455123459')->assertDontSee('replacement-fixture');
        $this->put(route('admin.countries.update', 'AE'), $this->payload(['exchange_rate' => null,
            'twilio_to' => '+971501234567', 'myfatoorah_enabled' => '0', 'cod_enabled' => '0',
            'tabby_enabled' => '1', 'tamara_enabled' => '1']))->assertSessionHasErrors(['tabby_enabled', 'tamara_enabled']);
    }

    public function test_flag_off_keeps_legacy_checkout_fee_currency_and_tenders_after_country_saves(): void
    {
        $this->admin();
        $this->assertFalse(config('app.multi_country'));
        Setting::where('key', 'currency_code')->firstOrFail()->update(['value' => 'AED']);
        Setting::updateOrCreate(['key' => 'shipping_fee'], ['value' => '14.50', 'group' => 'shipping']);
        Setting::updateOrCreate(['key' => 'free_shipping_threshold'], ['value' => '0', 'group' => 'shipping']);
        $uaeBefore = null;
        foreach (['AE' => '+971501234567', 'QA' => '+97455123456', 'OM' => '+96891234567'] as $code => $phone) {
            $this->put(route('admin.countries.update', $code), $this->payload(['twilio_to' => $phone,
                'shipping_fee' => $code === 'AE' ? '77' : '31', 'exchange_rate' => null]))->assertSessionHasNoErrors();
            if ($code === 'AE') {
                $uaeBefore = Country::findOrFail('AE')->getRawOriginal();
            } else {
                $this->assertSame($uaeBefore, Country::findOrFail('AE')->getRawOriginal());
            }
        }
        $product = Product::where('slug', 'amber-candle')->firstOrFail();
        $this->get(route('products.show', $product))->assertOk();
        $this->post(route('cart.store', $product), ['quantity' => 1])->assertSessionHasNoErrors();
        $this->withSession(['locale' => 'en'])->get(route('checkout.create'))->assertOk()->assertViewHas('shipping', fn ($quote) => $quote['fee'] === 14.5)
            ->assertViewHas('selectedPaymentMethod', 'cod')->assertSee('United Arab Emirates +971');
        $this->assertSame('AED', Setting::currencyCode());
        Http::assertNothingSent();
    }

    public function test_oman_can_be_saved_as_draft_activated_and_disabled_without_losing_keys(): void
    {
        $this->admin();
        $url = route('admin.countries.update', 'OM');
        $draft = $this->payload(['shipping_fee' => '', 'is_active' => '0', 'twilio_to' => '',
            'myfatoorah_environment' => 'test', 'country_credentials' => ['test_api_key' => 'oman-test']]);
        $this->put($url, $draft)->assertSessionHasNoErrors();
        $this->put($url, ['is_active' => '1'] + $draft)->assertSessionHasErrors(['twilio_to', 'shipping_fee']);
        $data = ['is_active' => '1', 'twilio_to' => '+96891234567', 'shipping_fee' => '1.125',
            'free_shipping_threshold' => '51.751', 'country_credentials' => []] + $draft;
        $this->put($url, $data)->assertSessionHasNoErrors();
        $country = Country::findOrFail('OM');
        $this->assertTrue($country->is_active);
        $this->assertSame('1.125', $country->shipping_fee);
        $this->assertSame('51.751', $country->free_shipping_threshold);
        $this->put($url, ['is_active' => '0'] + $data)->assertSessionHasNoErrors();
        $this->assertFalse($country->fresh()->is_active);
        $this->assertSame('oman-test', $country->fresh()->checkout_settings['credentials']['test_api_key']);
    }
}
