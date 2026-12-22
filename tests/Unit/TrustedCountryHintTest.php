<?php

namespace Tests\Unit;

use App\Services\Storefront\TrustedCountryHint;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TrustedCountryHintTest extends TestCase
{
    private function hint(mixed $allowlist, ?string $peer, string|array|null $value, array $other = []): ?string
    {
        config(['storefront_country.cloudflare_edges' => $allowlist]);
        $request = Request::create('/shop', 'GET', [], [], [], $other + ['STORE_CF_ORIGIN_VERIFIED' => '1']);
        $request->server->remove('REMOTE_ADDR');
        if ($peer !== null) {
            $request->server->set('REMOTE_ADDR', $peer);
        }
        if ($value !== null) {
            $request->headers->set('cf-ipcountry', $value);
        }

        return (new TrustedCountryHint)->fromRequest($request);
    }

    public function test_direct_allowlisted_peer_provides_only_the_supported_country(): void
    {
        // These are documentation-only fixture networks, never a production allowlist.
        $this->assertSame('AE', $this->hint(['198.51.100.8/30'], '198.51.100.11', 'AE'));
        $this->assertSame('QA', $this->hint(['198.51.100.10'], '198.51.100.10', 'qa'));
        $this->assertSame('OM', $this->hint(['2001:db8:1::/64'], '2001:db8:1::42', " om\t"));
        $this->assertNull($this->hint(['198.51.100.8/30'], '198.51.100.12', 'QA'));
        $this->assertNull($this->hint(['2001:db8:1::/64'], '2001:db8:2::42', 'AE'));
    }

    public function test_peer_identity_alone_decides_header_provenance(): void
    {
        $h = ['HTTP_X_FORWARDED_FOR' => '198.51.100.10', 'HTTP_CF_CONNECTING_IP' => '198.51.100.10',
            'HTTP_FORWARDED' => 'for=198.51.100.10', 'HTTP_X_REAL_IP' => '198.51.100.10'];
        $this->assertNull($this->hint(['198.51.100.10'], '198.51.100.10', 'QA',
            ['STORE_CF_ORIGIN_VERIFIED' => null, 'HTTP_STORE_CF_ORIGIN_VERIFIED' => '1']));
        $this->assertNull($this->hint(['198.51.100.10'], '198.51.100.10', 'QA', ['STORE_CF_ORIGIN_VERIFIED' => '0']));
        $this->assertNull($this->hint(['198.51.100.10'], '203.0.113.3', 'QA', $h));
        $this->assertNull($this->hint(['198.51.100.10'], null, 'QA', $h));
        $this->assertNull($this->hint(['198.51.100.10'], 'not-an-IP', 'QA', $h));
        $this->assertNull($this->hint(['127.0.0.1'], '127.0.0.1', 'QA', $h));
        $this->assertNull($this->hint(['fd00::/8'], 'fd00::12', 'OM', $h));
    }

    #[DataProvider('untrustedConfiguration')]
    public function test_configuration_fails_closed(mixed $edges): void
    {
        $this->assertNull($this->hint($edges, '198.51.100.11', 'AE'));
    }

    public static function untrustedConfiguration(): iterable
    {
        yield 'disabled' => [[]];
        yield 'not an array' => ['198.51.100.11'];
        yield 'bad entries' => [[null, ['bad'], '*', '198.51.100.11/x', '198.51.100.11/33', '198.51.100.11/1/2', '198.51.100.11/']];
        yield 'universal CIDR' => [['0.0.0.0/0', '::/0']];
    }

    #[DataProvider('unknownCountry')]
    public function test_missing_multiple_or_invalid_country_is_ignored(string|array|null $value): void
    {
        $this->assertNull($this->hint(['198.51.100.8/30'], '198.51.100.11', $value));
    }

    public static function unknownCountry(): iterable
    {
        foreach ([null, '', 'MA', 'US', 'XX', 'T1', 'QAT', 'A E', 'AE,OM', ['AE', 'QA'], "OM\r\n"] as $i => $value) {
            yield "unsupported $i" => [$value];
        }
    }
}