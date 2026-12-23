<?php

namespace App\Services\Storefront;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Optional country hint from a direct, operator-allowlisted Cloudflare edge.
 * REMOTE_ADDR must be the actual connection peer, not an address rewritten from a header.
 */
final class TrustedCountryHint
{
    public function fromRequest(Request $request): ?string
    {
        $edges = config('storefront_country.cloudflare_edges', []);
        // This non-HTTP server parameter must be set by ingress only after verifying OUR zone.
        if ($request->server->get('STORE_CF_ORIGIN_VERIFIED') !== '1' || ! is_array($edges) || $edges === []) {
            return null;
        }

        $headers = $request->headers->all('cf-ipcountry');
        if (count($headers) !== 1 || ! is_string($headers[0]) || strlen($headers[0]) > 16
            || ! preg_match('/\A[ \t]*([a-zA-Z]{2})[ \t]*\z/D', $headers[0], $match)) {
            return null;
        }
        $country = strtoupper($match[1]);
        if (! in_array($country, ['AE', 'QA', 'OM'], true)) {
            return null;
        }

        // Never use Request::ip(), X-Forwarded-For, CF-Connecting-IP or an address supplied in the URL.
        $peer = $request->server->get('REMOTE_ADDR');
        if (! is_string($peer) || ! filter_var($peer, FILTER_VALIDATE_IP)
            || IpUtils::checkIp($peer, IpUtils::PRIVATE_SUBNETS)) {
            return null;
        }

        foreach ($edges as $edge) {
            if (! is_string($edge)) {
                continue;
            }
            $edge = trim($edge);
            [$address, $bits] = array_pad(explode('/', $edge, 2), 2, null);
            if (! filter_var($address, FILTER_VALIDATE_IP)) {
                continue;
            }
            if ($bits !== null && (! preg_match('/^[1-9][0-9]{0,2}$/D', $bits)
                || (int) $bits > (str_contains($address, ':') ? 128 : 32))) {
                continue; // Invalid, wildcard, and whole-Internet trust rules never authorize a hint.
            }
            if (IpUtils::checkIp($peer, $edge)) {
                return $country;
            }
        }

        return null;
    }
}