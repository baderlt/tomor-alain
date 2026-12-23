<?php

namespace App\Services\Storefront;

use Illuminate\Http\Request;
use MaxMind\Db\Reader;
use Symfony\Component\HttpFoundation\IpUtils;

class LocalGeoIpCountryHint
{
    /** An approximate country hint only; no coordinates, account, external HTTP, or lookup logs. */
    public function detect(Request $request): ?string
    {
        $mode = config('storefront_country.geoip_source', 'off');
        if (! in_array($mode, ['direct', 'ingress'], true)) {
            return null;
        }
        if ($mode === 'ingress') {
            // Trusted server parameters, not HTTP_ headers, set only by the verifying ingress.
            if ($request->server->get('STORE_GEOIP_ORIGIN_VERIFIED') !== '1') {
                return null;
            }
            $ip = $request->server->get('STORE_GEOIP_VISITOR_IP');
        } else {
            $ip = $request->server->get('REMOTE_ADDR');
            if (! $this->globalUnicast($ip) || $request->isFromTrustedProxy()
                || $request->server->get('STORE_CF_ORIGIN_VERIFIED') === '1'
                || $request->server->get('STORE_GEOIP_ORIGIN_VERIFIED') === '1') {
                return null;
            }
            // These headers can only DISABLE direct lookup; they never identify a visitor.
            foreach (array_keys($request->headers->all()) as $header) {
                if (str_starts_with($header, 'cf-') || str_starts_with($header, 'x-forwarded-')
                    || in_array($header, ['forwarded', 'via', 'x-real-ip', 'true-client-ip', 'x-client-ip'], true)) {
                    return null;
                }
            }
        }
        if (! $this->globalUnicast($ip) || $this->configuredEdge($ip)) {
            return null;
        }
        try {
            $filename = $this->privateDatabase();
            if ($filename === null || ! class_exists(Reader::class)) {
                return null;
            }
            $reader = new Reader($filename);
            try {
                if ($reader->metadata()->databaseType !== 'GeoLite2-Country') {
                    return null;
                }
                $record = $reader->get($ip);
                $code = $record['country']['iso_code'] ?? null;

                return in_array($code, ['AE', 'QA', 'OM'], true) ? $code : null;
            } finally {
                $reader->close();
            }
        } catch (\Throwable) {
            // Missing/replaced/unreadable/corrupt database or unsupported address family.
            // Never include visitor identifiers in logs or exception reports for this optional hint.
            return null;
        }
    }

    private function globalUnicast(mixed $ip): bool
    {
        if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $bytes = inet_pton($ip);

        // FILTER_FLAG_GLOBAL_RANGE alone permits multicast on some supported PHP versions.
        return $bytes !== false && (strlen($bytes) === 4
            ? ord($bytes[0]) < 224 && ! str_starts_with($bytes, "\xc0\x58\x63")
            : ord($bytes[0]) !== 255 && ! str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff")
                && ! str_starts_with($bytes, "\x20\x02") && ! str_starts_with($bytes, "\x20\x01\0\0"));
    }

    private function configuredEdge(string $ip): bool
    {
        $edges = config('storefront_country.cloudflare_edges', []);
        if (! is_array($edges)) {
            return true; // Cannot rule out an edge under malformed operator configuration.
        }
        foreach ($edges as $edge) {
            if (! is_string($edge)) {
                return true;
            }
            [$network, $prefix] = array_pad(explode('/', $edge = trim($edge), 2), 2, null);
            if (! filter_var($network, FILTER_VALIDATE_IP)
                || ($prefix !== null && (! preg_match('/^[1-9]\d{0,2}$/D', $prefix)
                    || (int) $prefix > (str_contains($network, ':') ? 128 : 32)))) {
                return true;
            }
            if (IpUtils::checkIp($ip, $edge)) {
                return true;
            }
        }

        return false;
    }

    /** Operator-only check: inspect metadata, never a real visitor address or remote service. */
    public function hasUsableDatabase(): bool
    {
        try {
            $filename = $this->privateDatabase();
            if ($filename === null || ! class_exists(Reader::class)) {
                return false;
            }
            $reader = new Reader($filename);
            try {
                return $reader->metadata()->databaseType === 'GeoLite2-Country';
            } finally {
                $reader->close();
            }
        } catch (\Throwable) {
            return false;
        }
    }

    private function privateDatabase(): ?string
    {
        $given = config('storefront_country.geoip_database');
        if (! is_string($given) || $given === '' || str_contains($given, "\0")) {
            return null;
        }
        $path = str_replace('\\', '/', $given);
        $windows = DIRECTORY_SEPARATOR === '\\';
        if (str_starts_with($path, '//') || str_contains($path, '://') || array_intersect(['.', '..'], explode('/', $path))
            || ($windows ? ! preg_match('~^[A-Z]:/[^:]*$~iD', $path) : ! str_starts_with($path, '/'))
            || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'mmdb') {
            return null;
        }
        $canonical = realpath($path);
        if ($canonical === false || ! is_file($canonical) || ! is_readable($canonical)
            || strtolower(pathinfo($canonical, PATHINFO_EXTENSION)) !== 'mmdb') {
            return null;
        }
        $normalize = static function (string $p) use ($windows): string {
            $p = preg_replace('~/+~', '/', str_replace('\\', '/', $p));
            return rtrim($windows ? strtolower($p) : $p, '/');
        };
        $paths = [$normalize($path), $normalize($canonical)];
        foreach ([public_path(), storage_path('app/public')] as $public) {
            foreach ([$public, realpath($public) ?: $public] as $root) {
                foreach ($paths as $candidate) {
                    if (str_starts_with($candidate.'/', $normalize($root).'/')) {
                        return null;
                    }
                }
            }
        }

        return $canonical;
    }
}