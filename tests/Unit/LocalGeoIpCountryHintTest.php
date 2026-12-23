<?php

namespace Tests\Unit;

use App\Services\Storefront\LocalGeoIpCountryHint;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LocalGeoIpCountryHintTest extends TestCase
{
    private string $tmp;
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tomor-geoip-'.bin2hex(random_bytes(10));
        mkdir($this->tmp, 0700);
        $this->file = $this->tmp.DIRECTORY_SEPARATOR.'synthetic.mmdb';
        config(['storefront_country.geoip_source' => 'direct', 'storefront_country.geoip_database' => $this->file,
            'storefront_country.cloudflare_edges' => []]);
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
        rmdir($this->tmp);
        parent::tearDown();
    }

    private function detect(string $ip = '8.8.8.8', array $server = []): ?string
    {
        $request = Request::create('/shop', 'GET', [], [], [], $server + ['REMOTE_ADDR' => $ip]);

        return (new LocalGeoIpCountryHint)->detect($request);
    }

    /**
     * One synthetic MMDB node: both branches point to our generated record, not to any real geolocation.
     * MaxMind DB spec, v2 (24-bit search nodes, map/UTF-8/uint16 controls). No third-party dataset shipped.
     */
    private function fixture(?string $country = 'QA', string $databaseType = 'GeoLite2-Country', int $ipVersion = 4): void
    {
        $text = fn (string $s) => chr(0x40 + strlen($s)).$s;
        $uint = fn (int $n) => chr(0xa1).chr($n);
        $metadata = ['binary_format_major_version' => $uint(2), 'binary_format_minor_version' => $uint(0),
            'build_epoch' => $uint(1), 'ip_version' => $uint($ipVersion), 'node_count' => $uint(1),
            'record_size' => $uint(24), 'database_type' => $text($databaseType)];
        $map = chr(0xe0 + count($metadata));
        foreach ($metadata as $name => $v) {
            $map .= $text($name).$v;
        }
        $record = chr($country === null ? 0xe1 : 0xe2).$text('registered_country').chr(0xe1).$text('iso_code').$text('AE');
        if ($country !== null) {
            $record .= $text('country').chr(0xe1).$text('iso_code').$text($country);
        }
        file_put_contents($this->file, hex2bin('000011000011').str_repeat("\0", 16).$record."\xab\xcd\xefMaxMind.com".$map);
    }

    public function test_preflight_reads_country_metadata_without_performing_a_visitor_lookup(): void
    {
        $hint = new LocalGeoIpCountryHint;
        $this->assertFalse($hint->hasUsableDatabase());
        $this->fixture('OM');
        $this->assertTrue($hint->hasUsableDatabase());
        $this->fixture('OM', 'GeoLite2-City');
        $this->assertFalse($hint->hasUsableDatabase());
        file_put_contents($this->file, 'invalid local fixture');
        $this->assertFalse($hint->hasUsableDatabase());
    }

    public function test_real_reader_decodes_only_location_country_in_supported_markets(): void
    {
        foreach (['AE', 'QA', 'OM', 'XX', 'FR', null] as $country) {
            $this->fixture($country);
            $this->assertSame(in_array($country, ['AE', 'QA', 'OM'], true) ? $country : null, $this->detect());
        }
        $this->fixture('OM', 'GeoLite2-Country', 6);
        $this->assertSame('OM', $this->detect('2001:4860:4860::8888'));
        $this->fixture('QA', 'GeoLite2-City');
        $this->assertNull($this->detect());
    }

    public function test_disabled_invalid_missing_and_corrupt_files_return_no_hint(): void
    {
        $this->assertNull($this->detect());
        file_put_contents($this->file, 'not a database');
        $this->assertNull($this->detect());
        $this->fixture();
        config(['storefront_country.geoip_source' => 'off']);
        $this->assertNull($this->detect());
        config(['storefront_country.geoip_source' => 'wrong']);
        $this->assertNull($this->detect());
        config(['storefront_country.geoip_source' => 'direct']);
        foreach (['', 'relative.mmdb', 'php://memory', 'https://example.invalid/db.mmdb', '\\\\server\\share\\db.mmdb',
            $this->tmp.'/../'.basename($this->tmp).'/synthetic.mmdb'] as $bad) {
            config(['storefront_country.geoip_database' => $bad]);
            $this->assertNull($this->detect());
        }
    }

    public function test_public_root_is_rejected_even_for_valid_database(): void
    {
        $this->fixture();
        $original = public_path();
        try {
            app()->usePublicPath($this->tmp);
            $this->assertNull($this->detect());
        } finally {
            app()->usePublicPath($original);
        }
    }

    #[DataProvider('nonVisitorAddress')]
    public function test_only_public_unicast_visitor_addresses_are_looked_up(string $ip): void
    {
        $this->fixture();
        $this->assertNull($this->detect($ip));
    }

    public static function nonVisitorAddress(): iterable
    {
        foreach (['', 'n/a', '8.8.8.8, 1.1.1.1', '127.0.0.1', '10.0.0.1', '192.168.1.1', '100.64.1.2',
            '169.254.0.1', '192.0.2.1', '224.0.0.10', '239.255.255.255', '::1', 'fd01::1',
            '2001:db8::1', 'ff02::1', '::ffff:8.8.8.8', '2002:0808:0808::1'] as $ip) {
            yield $ip => [$ip];
        }
    }

    public function test_direct_mode_does_not_geolocate_a_known_proxy_or_use_its_headers(): void
    {
        $this->fixture();
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_CF_CONNECTING_IP', 'HTTP_CF_IPCOUNTRY',
            'HTTP_VIA', 'HTTP_X_REAL_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_FORWARDED_PROTO'] as $key) {
            $this->assertNull($this->detect('1.1.1.1', [$key => '8.8.8.8']));
        }
        $this->assertNull($this->detect('1.1.1.1', ['STORE_CF_ORIGIN_VERIFIED' => '1']));
        config(['storefront_country.cloudflare_edges' => ['1.1.1.0/24']]);
        $this->assertNull($this->detect('1.1.1.1'));
        config(['storefront_country.cloudflare_edges' => ['invalid']]);
        $this->assertNull($this->detect());
    }

    public function test_ingress_mode_requires_a_server_attested_visitor_and_never_substitutes_the_peer(): void
    {
        $this->fixture('OM');
        config(['storefront_country.geoip_source' => 'ingress', 'storefront_country.cloudflare_edges' => ['1.1.1.0/24']]);
        $verified = ['STORE_GEOIP_ORIGIN_VERIFIED' => '1'];
        $visitor = ['STORE_GEOIP_VISITOR_IP' => '8.8.8.8'];
        $this->assertSame('OM', $this->detect('1.1.1.1', $verified + $visitor));
        $this->assertNull($this->detect('8.8.8.8', $verified));
        $this->assertNull($this->detect('1.1.1.1', $visitor));
        $this->assertNull($this->detect('1.1.1.1', ['HTTP_STORE_GEOIP_ORIGIN_VERIFIED' => '1'] + $visitor));
        $this->assertNull($this->detect('1.1.1.1', ['HTTP_STORE_GEOIP_VISITOR_IP' => '8.8.8.8'] + $verified));
        foreach (['10.0.0.1', '::ffff:8.8.8.8', '1.1.1.8'] as $ip) {
            $this->assertNull($this->detect('1.1.1.1', ['STORE_GEOIP_VISITOR_IP' => $ip] + $verified));
        }
    }
}