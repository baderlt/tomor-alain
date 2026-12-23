# Market runtime checks (no customer traffic)

Run `php artisan storefront:market-preflight` on the relevant runtime to inspect **effective configuration** (including cached config). It does not connect to Redis, query a customer IP, contact Cloudflare or change any data. File/array caching and country detection off are allowed for isolated local development. An explicitly broken provider fails. To require the planned deployment configuration use:

```sh
php artisan storefront:market-preflight --require-redis --require-auto-country
```

- Reuse the existing Laravel Redis store (`CACHE_STORE=redis`). Select a valid PHP Redis client and Redis cache connection. Avoid duplicate environment entries. Never flush the shared cache: catalog candidates are versioned per country and language, while money/stock are hydrated afresh.
- Choose one trusted source for automatic country detection: either an updated licensed, readable, non-public GeoLite2 Country MMDB (`STORE_GEOIP_SOURCE=direct` only on real direct ingress, or `ingress` behind verified ingress), or authenticated Cloudflare origin with a maintained public edge allowlist. See [ingress requirements](storefront-country-context.md). Do not commit databases or credentials. With no source, no automatic Oman/Qatar detection is expected.
- Current full checkout: explicit session choice, saved manual cookie, trusted hints, then UAE if active. A URL query alone does not change the full-checkout market. Browsing-only Phase 4 can use a supported URL hint after network hints.
- A successful strict check is not live proof. On an isolated staging instance using the intended hosting stack (including FPM and effective configuration), verify a real Redis cache connection, different-country sessions and targeted invalidation using **staging-only** records; separately validate authentic ingress geolocation, manual choice overriding it, and unknown-country fallback. Never run tests or payment/notification calls on production just to verify these settings. Production commerce rollout gates remain independent.
