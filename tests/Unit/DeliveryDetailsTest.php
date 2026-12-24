<?php

namespace Tests\Unit;

use App\Services\Storefront\DeliveryDetails;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class DeliveryDetailsTest extends TestCase
{
    public function test_address_suggestion_resolves_emirate_and_neighborhood_without_city_center_proximity(): void
    {
        $details = new DeliveryDetails;
        app()->setLocale('ar');
        $this->assertSame([
            'city' => 'الشارقة',
            'address_lines' => ['الشارقة', 'المجاز'],
            'has_district' => true,
        ], $details->addressSuggestion('25.32354', '55.38774', 'AE'));

        $this->assertNull($details->suggestedLocation('24.94', '55.26')['city']);
        $this->assertSame([
            'city' => 'دبي',
            'address_lines' => ['دبي'],
            'has_district' => false,
        ], $details->addressSuggestion('24.94', '55.26', 'AE'));
        $this->assertSame('العين', $details->addressSuggestion('24.2075', '55.7447', 'AE')['city']);
        $this->assertSame('الشارقة', $details->addressSuggestion('25.322', '55.48', 'AE')['city']);
    }

    public function test_address_suggestion_keeps_uae_select_keys_and_suggests_districts_only_when_supported(): void
    {
        $details = new DeliveryDetails;
        app()->setLocale('fr');
        $this->assertSame('الشارقة', $details->addressSuggestion('25.32354', '55.38774', 'AE')['city']);
        $this->assertSame('Charjah', $details->addressSuggestion('25.32354', '55.38774', 'AE')['address_lines'][0]);

        app()->setLocale('en');
        $this->assertSame('Al Wakrah', $details->addressSuggestion('25.17151', '51.60337', 'QA')['city']);
        $muscat = $details->addressSuggestion('23.60136', '58.43111', 'OM');
        $this->assertSame('Muscat', $muscat['city']);
        $this->assertTrue($muscat['has_district']);
        $this->assertCount(3, $muscat['address_lines']);
        $this->assertNull($details->addressSuggestion('25.32354', '55.38774', 'QA'));
        $this->assertNull($details->addressSuggestion('24.94', ['55.26'], 'AE'));
        $this->assertNull($details->addressSuggestion('90.00000001', '180', 'AE'));
        $this->assertNull($details->addressSuggestion('25.44', '53.65', 'AE'));
    }

    // No persistence, HTTP requests, customer data, live phone calls or geocoding.
    private function data(array $overrides = [], string $deliveryCountry = 'AE'): array
    {
        return (new DeliveryDetails)->normalize($overrides + ['contact_country' => 'AE', 'phone' => '050 123 4567',
            'city' => 'Demo District', 'address' => "Demo building\nTest floor"], $deliveryCountry);
    }

    private function error(array $input, string $field, string $deliveryCountry = 'AE'): void
    {
        try {
            $this->data($input, $deliveryCountry);
            $this->fail('Expected validation on '.$field);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    public static function goodPhones(): array
    {
        return [
            ['AE', '٠٥٠ ١٢٣ ٤٥٦٧', '+971501234567'], ['AE', '۰۵۶-۱۲۳-۴۵۶۷', '+971561234567'],
            ['AE', '00971 (50) 123 4567', '+971501234567'], ['AE', '971501234567', '+971501234567'],
            ['AE', '02 234 5678', '+97122345678'], ['QA', '+974 3312 3456', '+97433123456'],
            ['QA', '٠٠٩٧٤ ٤٤١٢ ٣٤٥٦', '+97444123456'], ['QA', '۷۱۲۳ ۴۵۶۷', '+97471234567'],
            ['OM', '(92) 123456', '+96892123456'], ['OM', '00968-23123456', '+96823123456'],
            ['OM', '٩٠١٠ ١٢٣٤', '+96890101234'], ['OM', '96871123456', '+96871123456'],
            ['OM', '97123456', '+96897123456'], // Starts with 971 but is a valid 8-digit LOCAL Omani number.
        ];
    }

    #[DataProvider('goodPhones')]
    public function test_e164_keeps_contact_market_independent(string $region, string $input, string $expected): void
    {
        $q = $this->data(['contact_country' => $region, 'phone' => $input], $region === 'QA' ? 'OM' : 'QA');
        $this->assertSame($expected, $q['phone']);
        $this->assertSame($region, $q['contact_country']);
    }

    public function test_wrong_country_extensions_bad_prefix_and_nonvoice_are_rejected(): void
    {
        foreach ([
            ['AE', '+97433123456'], ['AE', '+9710501234567'], ['AE', '0511234567'], ['AE', '80012345'],
            ['AE', '0501234567#12'], ['AE', '0501234567 ext 1'], ['AE', '0501234567;1'],
            ['AE', '050(12(34))567'], ['AE', '050+1234567'], ['AE', "05012\n34567"], ['AE', '0501234567-'],
            ['AE', str_repeat('0', 81)], ['AE', ['0501234567']], ['AE', 501234567], ['QA', '033123456'],
            ['QA', '80011111'], ['QA', '999'], ['QA', '99123456'], ['QA', '0096812345678'],
            ['OM', '070123456'], ['OM', '70123456'], ['OM', '73123456'], ['OM', '90012345'],
            ['OM', '411111111111'], ['OM', '9999'], ['OM', '50123456'],
        ] as [$cc, $number]) {
            $this->error(['contact_country' => $cc, 'phone' => $number], 'phone');
        }
        $this->error(['contact_country' => 'US'], 'contact_country');
        $this->error([], 'delivery_country', 'US');
    }

    public function test_city_is_manually_entered_not_an_implicit_restriction_or_foreign_lookup(): void
    {
        $q = $this->data(['city' => '  حي   تجريبي  ', 'address' => "Building 4\r\nFloor 2", 'postal_code' => '00012',
            'maps_url' => 'https://example.invalid/never-used', 'delivery_country' => 'XX'], 'OM');
        $this->assertSame('حي تجريبي', $q['city']);
        $this->assertSame("Building 4\nFloor 2", $q['address']);
        $this->assertSame('00012', $q['postal_code']);
        $this->assertNull($q['maps_url']);
        $this->assertNull($q['latitude']);
        $this->assertNull($q['longitude']);
        $this->assertFalse($q['location_confirmed']);
        $this->assertArrayNotHasKey('delivery_country', $q);
        foreach ([['city', []], ['city', '    '], ['city', "Dubai\0"], ['city', str_repeat('X', 121)],
            ['address', str_repeat('A', 1001)], ['address', '    '], ['address', ['invalid']],
            ['postal_code', str_repeat('0', 33)], ['city', '----']] as [$field, $bad]) {
            $this->error([$field => $bad], $field);
        }
    }

    public function test_marker_is_only_hint_no_site_call_coordinates_canonical_and_fixed_map_origin(): void
    {
        $q = $this->data(['latitude' => '25.2912345678', 'longitude' => '51.5310004',
            'city' => 'My manually entered district', 'maps_url' => 'https://example.invalid/pin'], 'QA');
        $this->assertSame('25.291235', $q['latitude']);
        $this->assertSame('51.531000', $q['longitude']);
        $this->assertSame('My manually entered district', $q['city']);
        $this->assertSame('Doha', $q['suggested_city']);
        $this->assertFalse($q['location_confirmed']);
        $this->assertSame('https://www.google.com/maps/search/?api=1&query=25.291235%2C51.531000', $q['maps_url']);
        $q = $this->data(['longitude' => '55.270', 'latitude' => '25.200'], 'AE');
        $this->assertSame('Dubai', $q['suggested_city']); // A huge nominal Oman map rectangle also includes Dubai.
    }

    public function test_ambiguous_cross_border_far_or_conflicting_hint_requires_real_confirmation_or_clear_pin(): void
    {
        foreach ([
            ['QA', '23.59', '58.41', null], // Muscat reference, outside Qatar.
            ['AE', '24.23', '55.76', null], // In Oman near Al Ain; country is known, city is ambiguous.
            ['OM', '22.00', '59.80', null], // Within the coarse box but unknown far-from-reference point.
            ['QA', '25.29', '51.53', 'AE'], // Never trust a posted country hint as proof.
            ['AE', '0.00', '0.00', 'AE'], // Matching hint cannot bypass bounds.
        ] as [$cc, $y, $x, $hint]) {
            $fields = ['latitude' => $y, 'longitude' => $x, 'location_country' => $hint];
            $this->error($fields, 'location_confirmed', $cc);
            $this->error($fields + ['location_confirmed' => 'false'], 'location_confirmed', $cc);
            $q = $this->data($fields + ['location_confirmed' => '1'], $cc);
            $this->assertTrue($q['location_confirmed']);
            $expected = match ($y) {
                '23.59' => ['OM', 'Muscat'],
                '24.23' => ['OM', null],
                '25.29' => ['QA', 'Doha'],
                default => [null, null],
            };
            $this->assertSame($expected, [$q['suggested_country'], $q['suggested_city']]);
            $this->assertSame('Demo District', $q['city']);
            $this->assertStringStartsWith('https://www.google.com/maps/search/', $q['maps_url']);
        }
        $this->error(['latitude' => '25.29', 'longitude' => '51.53', 'city' => 'Al Wakrah'], 'location_confirmed', 'QA');
        $manual = $this->data(['latitude' => '', 'longitude' => '', 'location_confirmed' => '1']);
        $this->assertNull($manual['maps_url']);
        $this->assertFalse($manual['location_confirmed']);
    }

    public function test_manual_area_is_independent_bounded_and_optional(): void
    {
        $this->assertNull($this->data()['area']);
        $this->assertNull($this->data(['area' => ''])['area']);
        $area = '  حي   النهضة ٢  ';
        $q = $this->data(['area' => $area, 'city' => 'Other town', 'address' => 'Building 4', 'contact_country' => 'QA',
            'phone' => '33123456'], 'OM');
        $this->assertSame('حي النهضة ٢', $q['area']);
        $this->assertSame('Other town', $q['city']);
        $this->assertSame('Building 4', $q['address']);
        $this->assertSame(str_repeat('ح',160), $this->data(['area' => str_repeat('ح',160)])['area']);
        foreach ([str_repeat('ح',161), [], "hello\0", '<b>district</b>'] as $bad) {
            $this->error(['area' => $bad], 'area');
        }
    }

    public function test_offline_locality_is_not_the_chosen_country_and_input_cannot_spoof_it(): void
    {
        $this->assertSame([null,null], array_map(fn ($key) => $this->data(['suggested_country'=>'OM',
            'suggested_city'=>'Muscat'])[$key], ['suggested_country','suggested_city']));
        foreach ([['25.42','51.41','Umm Salal'],['26.13','51.20','Al Shamal']] as [$y,$x,$city]) {
            $fields = ['latitude'=>$y, 'longitude'=>$x, 'city'=>'My manually entered locality'];
            $this->error($fields,'location_confirmed','AE');
            $result = $this->data($fields + ['location_confirmed'=>'1'], 'AE');
            $this->assertSame('QA', $result['suggested_country']);
            $this->assertSame($city, $result['suggested_city']);
            $this->assertSame('My manually entered locality', $result['city']);
        }
        // An ambiguous city does not make the country ambiguous.
        $q = $this->data(['latitude'=>'25.290','longitude'=>'51.475'], 'QA');
        $this->assertNull($q['suggested_city']);
        $this->assertSame('QA', $q['suggested_country']);
    }

    public function test_market_detection_covers_outlying_areas_and_enclaves_without_guessing_a_city(): void
    {
        $validator = new DeliveryDetails;
        $this->assertSame(['country' => 'AE', 'city' => null], $validator->suggestedLocation('24.94', '55.26'));
        $this->assertSame(['country' => 'QA', 'city' => null], $validator->suggestedLocation('24.7', '51.2'));
        $this->assertSame(['country' => 'OM', 'city' => null], $validator->suggestedLocation('22.5', '57.75'));
        $this->assertSame(['country' => 'OM', 'city' => null], $validator->suggestedLocation('25.293', '56.278'));
        $this->assertNull($validator->suggestedLocation('22.00', '59.80'));
        $this->error(['latitude' => '24.94', 'longitude' => '55.26'], 'location_confirmed', 'OM');
    }

    public function test_global_limits_check_before_rounding_and_reject_malformed_even_with_confirmation(): void
    {
        foreach ([['90.00000001', '0', 'latitude'], ['-90.1', '0', 'latitude'], ['1', '180.0000001', 'longitude'],
            ['1', '-181', 'longitude'], [null, '30', 'latitude'], ['22', '', 'longitude'],
            ['1e1', '1', 'latitude'], [['a'], 2, 'latitude'], [NAN, 1, 'latitude'],
            ['1', 'https://example.invalid', 'longitude']] as [$lat, $lon, $field]) {
            $this->error(['latitude' => $lat, 'longitude' => $lon, 'location_confirmed' => '1'], $field);
        }
        $q = $this->data(['latitude' => '-90', 'longitude' => '180', 'location_confirmed' => true]);
        $this->assertSame('-90.000000', $q['latitude']);
        $this->assertSame('180.000000', $q['longitude']);
    }
}
