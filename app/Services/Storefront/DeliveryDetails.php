<?php

namespace App\Services\Storefront;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Offline address preview. An active delivery market is supplied by the caller.
 * Telephone plan structure does not establish ownership, reachability or SMS support.
 */
final class DeliveryDetails
{
    // Ordinary voice contacts only; no emergency, premium, toll-free, pager or IoT numbers.
    // Regulator references for maintenance (number allocations can change):
    // AE: tdra.gov.ae/en/consumer-tool-hub/topics/porting-numbers
    // QA: ITU Operational Bulletin 1266, p.6, as submitted by CRA.
    // OM: ITU Operational Bulletin 1325, p.10, as submitted by TRA.
    private const NATIONAL = [
        'AE' => '/^(?:5[024568][0-9]{7}|[234679][2-8][0-9]{6})$/D',
        'QA' => '/^[3-7][0-9]{7}$/D',
        'OM' => '/^(?:(?:2[1-6]|7[124-9]|9[1-9])[0-9]{6}|90[1-9][0-9]{5})$/D',
    ];

    /** Approximate public map references for orientation, not administrative boundaries or a service-area list. */
    public static function countries(): array
    {
        $data = [
            'AE' => ['prefix' => '+971', 'center' => [24.35, 54.30], 'bounds' => [[22.60, 51.55], [26.15, 56.50]], 'zoom' => 7,
                'places' => ['Abu Dhabi' => [24.46, 54.37], 'Dubai' => [25.20, 55.27], 'Sharjah' => [25.35, 55.42],
                    'Ajman' => [25.40, 55.48], 'Al Ain' => [24.21, 55.74], 'Fujairah' => [25.12, 56.34],
                    'Ras Al Khaimah' => [25.79, 55.94], 'Umm Al Quwain' => [25.56, 55.55]]],
            'QA' => ['prefix' => '+974', 'center' => [25.32, 51.22], 'bounds' => [[24.45, 50.70], [26.22, 52.00]], 'zoom' => 8,
                'places' => ['Doha' => [25.29, 51.53], 'Al Rayyan' => [25.29, 51.42], 'Al Wakrah' => [25.17, 51.60],
                    'Al Khor' => [25.68, 51.50], 'Lusail' => [25.42, 51.49], 'Umm Salal' => [25.42, 51.41], 'Al Shamal' => [26.13, 51.20]]],
            'OM' => ['prefix' => '+968', 'center' => [21.30, 56.50], 'bounds' => [[16.60, 51.85], [26.58, 60.00]], 'zoom' => 6,
                'places' => ['Muscat' => [23.59, 58.41], 'Salalah' => [17.02, 54.09], 'Sohar' => [24.34, 56.73],
                    'Nizwa' => [22.93, 57.53], 'Sur' => [22.57, 59.53], 'Al Buraimi' => [24.25, 55.79],
                    'Khasab' => [26.18, 56.24]]],
        ];
        foreach ($data as $code => $entry) {
            $data[$code]['regions'] = array_keys($entry['places']);
        }

        return $data;
    }

    public static function boundaries(): array
    {
        // Made with Natural Earth, public-domain 1:10m Admin 0 Countries v5.1.2.
        // Generalized longitude/latitude outlines for country suggestions, not delivery zones.
        return json_decode(file_get_contents(resource_path('data/delivery-boundaries.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function normalize(array $body, string $deliveryCountry): array
    {
        $countries = self::countries();
        $contact = $body['contact_country'] ?? null;
        $errors = [];
        if (! isset($countries[$deliveryCountry])) {
            $errors['delivery_country'] = __('store-delivery.invalid_country');
        }
        if (! is_string($contact) || ! isset($countries[$contact])) {
            $errors['contact_country'] = __('store-delivery.invalid_country');
        }
        $phone = isset($errors['contact_country']) ? null : $this->phone($body['phone'] ?? null, $contact, $countries[$contact]['prefix']);
        if ($phone === null) {
            $errors['phone'] = __('store-delivery.invalid_phone');
        }
        $city = $this->text($body['city'] ?? null, 120);
        $area = $this->text($body['area'] ?? null, 160);
        if (! $this->absent($body['area'] ?? null) && $area === null) {
            $errors['area'] = __('store-delivery.invalid_area');
        }
        $address = $this->text($body['address'] ?? null, 1000, multiline: true);
        $note = $this->text($body['note'] ?? null, 1500, multiline: true);
        if (! $this->absent($body['note'] ?? null) && $note === null) {
            $errors['note'] = __('validation.string', ['attribute' => __('store.note')]);
        }
        $postal = $this->text($body['postal_code'] ?? null, 32);
        if ($city === null) {
            $errors['city'] = __('store-delivery.invalid_city');
        }
        if ($address === null) {
            $errors['address'] = __('store-delivery.invalid_address');
        }
        if (! $this->absent($body['postal_code'] ?? null) && $postal === null) {
            $errors['postal_code'] = __('store-delivery.invalid_postal');
        }

        $latRaw = $body['latitude'] ?? null;
        $lonRaw = $body['longitude'] ?? null;
        $hasPin = ! $this->absent($latRaw) || ! $this->absent($lonRaw);
        $lat = $this->coordinate($latRaw, 90);
        $lon = $this->coordinate($lonRaw, 180);
        if ($hasPin && ($lat === null || $lon === null)) {
            $errors[$lat === null ? 'latitude' : 'longitude'] = __('store-delivery.invalid_point');
        }

        $confirmation = $body['location_confirmed'] ?? null;
        $confirmed = in_array($confirmation, [true, 1, '1'], true);
        if (! $confirmed && ! in_array($confirmation, [null, '', false, 0, '0'], true)) {
            $errors['location_confirmed'] = __('store-delivery.confirm_point');
        }
        $hint = $body['location_country'] ?? null; // Untrusted reverse/UI hint can only ADD a warning, never prove a country.
        if (! $this->absent($hint) && (! is_string($hint) || ! preg_match('/^[A-Z]{2}$/D', $hint))) {
            $errors['location_country'] = __('store-delivery.invalid_country');
        }

        $suggested = null;
        if ($lat !== null && $lon !== null && isset($countries[$deliveryCountry])) {
            $suggested = $this->pinLocation($countries, (float) $lat, (float) $lon);
            $hintMismatch = ! $this->absent($hint) && $hint !== $deliveryCountry;
            // A recognizable foreign pin is a warning, not a command to change destination or city.
            $uncertainMarket = ($suggested['country'] ?? null) !== $deliveryCountry;
            $knownMismatch = $city !== null && isset($suggested['city'])
                && in_array(Str::lower($city), array_map(Str::lower(...), $countries[$deliveryCountry]['regions']), true)
                && Str::lower($city) !== Str::lower($suggested['city']);
            if ($knownMismatch && ! $confirmed) {
                $mappedCity = $this->addressSuggestion($lat, $lon, $deliveryCountry)['city'] ?? '';
                $knownMismatch = Str::lower($city) !== Str::lower($mappedCity);
            }
            if (($uncertainMarket || $hintMismatch || $knownMismatch) && ! $confirmed) {
                $errors['location_confirmed'] = __('store-delivery.confirm_point');
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return ['contact_country' => $contact, 'phone' => $phone, 'city' => $city, 'area' => $area, 'address' => $address,
            'note' => $note, 'postal_code' => $postal, 'latitude' => $lat, 'longitude' => $lon,
            'location_confirmed' => $hasPin && $confirmed, 'suggested_country' => $suggested['country'] ?? null, 'suggested_city' => $suggested['city'] ?? null,
            'maps_url' => ! $hasPin ? null : 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($lat.','.$lon)];
    }

    public function suggestedLocation(mixed $latitude, mixed $longitude): ?array
    {
        $lat = $this->coordinate($latitude, 90);
        $lng = $this->coordinate($longitude, 180);

        return $lat === null || $lng === null ? null : $this->pinLocation(self::countries(), (float) $lat, (float) $lng);
    }

    /** Local lookup only. The customer can review or edit the suggestion before checkout. */
    public function addressSuggestion(mixed $latitude, mixed $longitude, string $market): ?array
    {
        $lat = $this->coordinate($latitude, 90);
        $lon = $this->coordinate($longitude, 180);
        if ($lat === null || $lon === null || ! isset(self::NATIONAL[$market])) {
            return null;
        }

        $lat = (float) $lat;
        $lon = (float) $lon;
        $pin = $this->pinLocation(self::countries(), $lat, $lon);
        if (($pin['country'] ?? null) !== $market) {
            return null;
        }

        $regions = $this->readLocationData('regions', $market);
        $region = $this->regionAt($regions, $lat, $lon);
        if ($region === null) {
            return null;
        }

        [$english, $arabic] = $region;
        // Al Ain is a separate store delivery option within the emirate of Abu Dhabi.
        $near = $pin['city'];
        $city = match ($market) {
            'AE' => $english === 'Abu Dhabi' && $this->inAlAin($lat, $lon) ? 'Al Ain' : $english,
            'QA' => $english === 'Al Daayen' && $near === 'Lusail' ? 'Lusail' : $english,
            'OM' => $near ?? $english,
        };
        $locale = app()->getLocale();
        $regionLabel = $this->localityLabel($english, $arabic, $locale);
        $cityLabel = $city === $english ? $regionLabel : $this->localityLabel($city, null, $locale);
        $district = $this->neighborhoodAt($market, $regions, $english, $lat, $lon, $locale);

        return [
            'city' => $market === 'AE' ? $this->localityLabel($city, null, 'ar') : $cityLabel,
            'address_lines' => array_values(array_unique(array_filter([$cityLabel, $regionLabel, $district]))),
            'has_district' => $district !== null,
        ];
    }

    private function readLocationData(string $layer, string $market): array
    {
        return json_decode(file_get_contents(public_path("checkout-address-data/delivery-{$layer}-{$market}.json")), true, flags: JSON_THROW_ON_ERROR);
    }

    private function inAlAin(float $lat, float $lon): bool
    {
        [$west, $south, $east, $north, $polygons] = json_decode(
            file_get_contents(public_path('checkout-address-data/delivery-region-al-ain.json')), true, flags: JSON_THROW_ON_ERROR,
        );

        return $lon >= $west && $lon <= $east && $lat >= $south && $lat <= $north && $this->insidePolygons($polygons, $lat, $lon);
    }

    private function localityLabel(string $english, ?string $arabic, string $locale): string
    {
        $key = 'store-delivery.cities.'.$english;
        $translated = __($key, [], $locale);

        return $translated !== $key ? $translated : ($locale === 'ar' ? $arabic ?? $english : $english);
    }

    private function regionAt(array $regions, float $lat, float $lon): ?array
    {
        $match = null;
        foreach ($regions as [$english, $arabic, [$west, $south, $east, $north], $polygons]) {
            if ($lon < $west || $lon > $east || $lat < $south || $lat > $north || ! $this->insidePolygons($polygons, $lat, $lon)) {
                continue;
            }
            if ($match !== null) {
                return null;
            }
            $match = [$english, $arabic];
        }

        return $match;
    }

    private function neighborhoodAt(string $market, array $regions, string $region, float $lat, float $lon, string $locale): ?string
    {
        $nearest = $second = INF;
        $label = null;
        foreach ($this->readLocationData('neighborhoods', $market) as [$y, $x, $english, $arabic]) {
            // Nearby named places are hints. Ignore distant or nearly tied neighborhoods and those across a boundary.
            $km = 111.2 * hypot($y - $lat, ($x - $lon) * cos(deg2rad($lat)));
            if ($km > 1.5 || $km >= $second || ($this->regionAt($regions, $y, $x)[0] ?? null) !== $region) {
                continue;
            }
            if ($km < $nearest) {
                $second = $nearest;
                $nearest = $km;
                $label = $locale === 'ar' ? $arabic ?? $english : $english;
            } else {
                $second = $km;
            }
        }

        return $label !== null && $second - $nearest >= 0.15 ? $label : null;
    }

    private function pinLocation(array $countries, float $lat, float $lng): ?array
    {
        $country = $this->countryAt($lat, $lng);
        if ($country === null) {
            return null;
        }

        $near = $this->locality($countries, $lat, $lng);

        return ['country' => $country, 'city' => ($near['country'] ?? null) === $country ? $near['city'] : null];
    }

    private function countryAt(float $lat, float $lon): ?string
    {
        $match = null;
        foreach (self::boundaries() as $code => $polygons) {
            if (! $this->insidePolygons($polygons, $lat, $lon)) {
                continue;
            }
            if ($match !== null) {
                return null; // Leave overlapping outlines unclassified.
            }
            $match = $code;
        }

        return $match;
    }

    private function insidePolygons(array $polygons, float $lat, float $lon): bool
    {
        foreach ($polygons as $polygon) {
            if (! $this->insideRing($polygon[0], $lat, $lon)) {
                continue;
            }
            foreach (array_slice($polygon, 1) as $hole) {
                if ($this->insideRing($hole, $lat, $lon)) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    private function insideRing(array $ring, float $lat, float $lon): bool
    {
        $inside = false;
        [$previousLon, $previousLat] = end($ring);
        foreach ($ring as [$x, $y]) {
            if (($y > $lat) !== ($previousLat > $lat) && $lon < ($previousLon - $x) * ($lat - $y) / ($previousLat - $y) + $x) {
                $inside = ! $inside;
            }
            [$previousLon, $previousLat] = [$x, $y];
        }

        return $inside;
    }

    private function phone(mixed $input, string $contact, string $prefix): ?string
    {
        if (! is_string($input) || strlen($input) > 160 || ! mb_check_encoding($input, 'UTF-8') || mb_strlen($input) > 40) {
            return null;
        }
        $value = strtr($input, array_combine(preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY),
            str_split('01234567890123456789')));
        // Only balanced digit groups and visible phone separators. Never strip unknown symbols, extensions or controls.
        $value = preg_replace('/^\p{Zs}+|\p{Zs}+$/u', '', $value);
        if (! preg_match('/^\+?(?:[0-9]|\([0-9]+\))(?:[0-9\p{Zs}().-]*[0-9)])?$/uD', $value)
            || strpbrk(preg_replace('/\([0-9]+\)/', '', $value), '()') !== false) {
            return null;
        }
        $value = preg_replace('/[\p{Zs}().-]/u', '', $value);
        $international = str_starts_with($value, '+') || str_starts_with($value, '00');
        if ($international) {
            $digits = substr($value, str_starts_with($value, '+') ? 1 : 2);
            if (! str_starts_with($digits, substr($prefix, 1))) {
                return null;
            }
            $national = substr($digits, 3);
        } elseif (strlen($value) >= 11 && str_starts_with($value, substr($prefix, 1))) {
            $national = substr($value, 3);
        } else {
            $national = $contact === 'AE' && str_starts_with($value, '0') ? substr($value, 1) : $value;
        }

        return preg_match(self::NATIONAL[$contact], $national) ? $prefix.$national : null;
    }

    private function coordinate(mixed $input, int $limit): ?string
    {
        if (is_float($input) && is_finite($input)) {
            $input = json_encode($input, JSON_PRESERVE_ZERO_FRACTION);
        }
        if ((! is_string($input) && ! is_int($input)) || strlen((string) $input) > 22
            || ! preg_match('/^-?[0-9]{1,3}(?:\.[0-9]{1,16})?$/D', (string) $input)) {
            return null;
        }
        $n = BigDecimal::of($input);
        if ($n->abs()->isGreaterThan($limit)) {
            return null; // Check bounds before reducing retained precision.
        }

        return (string) $n->toScale(6, RoundingMode::HalfUp);
    }

    private function text(mixed $input, int $max, bool $multiline = false): ?string
    {
        if (! is_string($input) || strlen($input) > $max * 4 || ! mb_check_encoding($input, 'UTF-8')
            || mb_strlen($input) > $max || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F\x{202A}-\x{202E}\x{2066}-\x{2069}<>]/u', $input)
            || (! $multiline && preg_match('/[\r\n\t]/', $input))) {
            return null;
        }
        $value = $multiline ? trim(preg_replace('/\r\n?/', "\n", $input)) : Str::squish($input);

        return preg_match('/[\p{L}\p{N}]/u', $value) ? $value : null;
    }

    private function absent(mixed $s): bool
    {
        return $s === null || $s === '';
    }

    /** A near-city suggestion, never an exact border, deliverability decision or geocoder. */
    private function locality(array $countries, float $lat, float $lon): ?array
    {
        $near = [];
        foreach ($countries as $code => $country) {
            foreach ($country['places'] as $name => [$y, $x]) {
                // Equirectangular distance is sufficient only for this small display radius.
                $km = 111.2 * hypot($y - $lat, ($x - $lon) * cos(deg2rad(($y + $lat) / 2)));
                if ($km <= 15) {
                    $near[] = ['country' => $code, 'city' => $name, 'km' => $km];
                }
            }
        }
        usort($near, fn ($a, $b) => $a['km'] <=> $b['km']);
        $first = $near[0] ?? null;
        if ($first === null || $first['km'] > 12) {
            return null;
        }
        [[$south, $west], [$north, $east]] = $countries[$first['country']]['bounds'];
        if ($lat < $south || $lat > $north || $lon < $west || $lon > $east) {
            return null;
        }
        foreach (array_slice($near, 1) as $other) {
            if ($other['country'] !== $first['country'] || $other['km'] - $first['km'] < 1) {
                return null; // Border or two nearly equidistant reference towns: ask instead of guessing.
            }
        }

        return $first;
    }
}
