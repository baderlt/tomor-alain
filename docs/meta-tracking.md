# Meta Pixel and Conversions API

## Implementation and store audit

The application is Laravel 13.16.1 (composer requires ^13.8), PHP 8.3+, Blade and Vite. It uses a session cart, product/variant SKUs, current promotional prices, server-calculated shipping, and guest checkout. Order creation locks stock in a database transaction and has its own unique checkout idempotency key. COD accepts a successfully created pending order. MyFatoorah must verify invoice identity, customer reference, amount, currency and successful transaction before marking an order paid. These business rules are unchanged.

The local database uses MAD. The owner confirmed production charges AED. Tracking reads `Setting::currencyCode()` for product/cart events and the saved `Order::currency` for order events; it does not relabel MAD as AED or convert prices. Confirm the existing production currency setting is AED before activation. The owner also confirmed local telephone numbers should use UAE +971 normalization.

There was no existing Meta integration or consent mechanism. The Snapchat Pixel remains unchanged. General settings are shared with storefront views, so the CAPI secret uses server-only Laravel configuration instead of the public settings collection. The PDF token was not copied into source or the local environment. Pre-existing APP_KEY and MAIL_PASSWORD values were removed from `.env.example`; actual `.env` was not modified.

## Event mapping

| Event | Trigger and source | Browser | CAPI | Identity |
| --- | --- | --- | --- | --- |
| PageView | Each rendered public storefront layout | Yes, async Pixel; noscript fallback | No, intentionally browser-only | UUID per document; no deduplication needed |
| ViewContent | Active product detail response, or an actually displayed product preview | Yes | Yes | One server UUID returned in page configuration or preview response |
| AddToCart | `CartService::add` returns successfully | Yes, successful AJAX response or next page for a normal POST | Yes | One server UUID; quantity is the amount added, not accumulated cart quantity |
| InitiateCheckout | Nonempty checkout page after resolving current cart | Yes | Yes | One server UUID per checkout entry |
| AddPaymentInfo | Validated checkout creates an order with an accepted payment method | Yes, on first return to success/payment-failed page in the checkout session | Yes, after commit | One persisted UUID per order/event name |
| Purchase | Committed COD order creation, or verified MyFatoorah paid state | Yes, first eligible return in the checkout session | Yes, independent of browser return | One persisted UUID per order/event name |

Product preview prefetch requests do not produce events. A CSRF-protected, throttled POST records the view only after display. Its product data is resolved on the server. Failed cart operations, cart quantity updates/removals, empty checkout, invalid checkout, payment initiation and arbitrary success URLs do not produce Purchase events.

The online AddPaymentInfo browser copy is deliberately deferred until return, to preserve the current direct payment redirect. If the customer never returns, only CAPI sends that copy. The same limitation applies to browser Purchase after a webhook-only payment. Browser order events expire after 24 hours and require the original checkout session; revisiting old success links does not replay conversions. Disabling JavaScript leaves the PageView noscript fallback and server business events available.

## Architecture, deduplication and failure handling

`MetaEventData` builds values from existing models. SKUs match the order-item SKU snapshot and existing structured product data. Product views use the initially displayed variant; additions use the selected variant. Product/addition value is quantity times current unit price. Checkout value includes the current shipping quote. Purchase uses final order total, including saved shipping and discounts; item prices/quantities come from order items. This store currently applies no separate tax calculation and creates orders with zero discount_total.

`MetaTracking` records encrypted payloads in `meta_events` and exposes only event name, ID and custom product/value data to JavaScript. The browser calls `fbq('trackSingle', pixelId, eventName, customData, {eventID})`. CAPI sends the same `event_name` and `event_id` from the persisted payload. Destination Pixel ID is saved with each event.

The database unique constraint on `(order_id, event_name)` ensures one Purchase identity and one AddPaymentInfo identity per order. Success pages only claim existing browser events; an atomic update allows one browser claim across tabs/refreshes. Delivered server records are not resent. Concurrent delivery workers use an atomic 60-second lease. A transport timeout or worker crash can cause a retry of the same logical event, always using the same ID and original timestamp. This is an at-least-once transport with Meta deduplication, not a claim of exactly-once network delivery.

`SendMetaEvent` uses the existing default queue. When the default driver is sync/null it selects the existing database queue instead, so checkout never waits for Meta HTTP. Jobs contain only a ledger row ID, not the token or customer data. CAPI HTTP has a two-second connection timeout, five-second total timeout, and disabled redirects. A successful response must include `events_received: 1` before marking delivery complete.

`meta:deliver` runs every minute through the existing scheduler. It recovers recent qualifying purchases that have an original AddPaymentInfo context, then delivers pending records. It handles queue-dispatch failures and bounded API retries: at most eight attempts within 24 hours, with increasing backoff capped at one hour. Each run processes at most 100 records. Unsent records beyond that limit remain for inspection; they are not silently relabeled as fresh conversions. The scheduler is required for retries even when queue workers run.

Tracking runs after order/payment commit, and tracking failures are caught independently of checkout. An event-storage outage during the initial checkout-context write can still lose tracking for that order: preserving a legitimate order takes precedence over rolling it back for analytics. Recovery does not invent missing historical customer context. Logs identify the event/status/attempt without logging response bodies, exceptions, tokens or matching data.

## Customer matching and privacy

Sent when available:

- `em`: trim and lowercase a valid email, then SHA-256.
- `ph`: strip formatting; normalize explicit international prefixes or owner-confirmed UAE local formats to country-code digits, then SHA-256. Unknown/invalid formats are omitted.
- `ct`: lowercase the actual supplied city/emirate and remove spaces, punctuation and digits, then SHA-256. Translated map placeholders are omitted.
- `client_ip_address` and `client_user_agent`: actual checkout/view request data, unhashed.
- `fbp` and `fbc`: validated `_fbp`/`_fbc` cookies, unhashed. Laravel excludes these two browser-owned cookies from decryption. Existing valid cookies are not overwritten.

When a real `fbclid` arrives without a valid `_fbc`, its click identifier and receipt time form an `fbc` value retained in the session. There is no fabricated click ID and no fake `_fbp`. For server payment callbacks, matching data comes from the encrypted original checkout payload, never the gateway IP/User-Agent. Source URLs omit query strings; same-origin referrers supply the originating page for AJAX requests. Private order tokens are not sent as source URLs.

The checkout creates synthetic `client_#########` names, has no customer account identity, and collects no reliable country/postcode. Therefore `fn`, `ln`, `external_id`, `country`, `zp` and a separate `st` are not invented or sent. City/emirate is the existing `city` field. Currency and telephone normalization do not establish customer residence.

No consent architecture exists in the repository, so this change does not claim to enforce consent. Activation follows the existing storefront tracking behavior. Ledger payloads are encrypted with Laravel's APP_KEY and hidden from model JSON. Retain that key across deployments. No ledger cleanup is automated: purchase identity rows must survive to preserve idempotency. Establish retention/redaction of payloads separately without deleting purchase identity records.

## Configuration and deployment

Only these Meta environment variables are used:

```dotenv
META_PIXEL_ID=1402377402105823
META_CAPI_ENABLED=true
META_CAPI_ACCESS_TOKEN=
META_CAPI_TEST_EVENT_CODE=
META_API_VERSION=v26.0
```

Set the active token securely on the server; never paste it into a public settings field, frontend file, deployment log, or command history. The example has CAPI disabled and no token. A blank Pixel ID disables tracking. A missing token disables server delivery gracefully while allowing browser tracking. Events created while CAPI is disabled are not automatically backfilled. `META_CAPI_TEST_EVENT_CODE` is optional and must be blank after testing.

Revoke and replace the PDF's token before activation: a redaction attempt failed during PDF extraction and exposed it in task tool output. It was not used in API requests or saved in application files. Also replace any active credentials that previously appeared in the repository's `.env.example`.

From the deployed application directory, using the project's PHP 8.3+ runtime:

```sh
php artisan migrate --force
npm ci
npm run build
php artisan config:cache
php artisan route:cache
php artisan view:clear
php artisan queue:restart
```

If CI supplies the built `public/build` directory, omit production `npm ci` and `npm run build`. Route cache must be rebuilt because a preview-tracking route was added. No new package or dependency install is required for PHP.

Keep the existing worker consuming `mail,default` and the existing once-per-minute `php artisan schedule:run` cron. No new queue name is introduced. Without a persistent worker, the scheduled command still delivers from the ledger. `php artisan meta:deliver` manually runs the same recovery/delivery pass; it sends real configured events, so use the test code when validating.

Do not run migrations or tests against production merely to validate development. The added tests use the existing mandatory in-memory SQLite guard and fake all external HTTP.

## Local verification commands

```sh
php artisan test --compact
php vendor/bin/pint --dirty --test
node --test tests/js/meta-tracking.test.mjs
npm run build
```

Feature tests cover payloads, values, variants, AED/MAD behavior, invalid actions, online payment gating, repeated callbacks, idempotent COD, browser claims, retries, encrypted storage, click IDs, cookies, scheduler recovery and rollback/failure isolation. JavaScript tests cover asynchronous loading, shared event IDs, repeated calls, missing configuration and blocked Pixel behavior. No test contacts Meta. Live Pixel receipt and Meta deduplication need the following external verification.

Verified on 2026-09-19: full PHP suite **76 passed, 0 failed (821 assertions)**, including **17 new integration tests (124 assertions)**. The original baseline was **59 passed (697 assertions)**. JavaScript helper tests: **4 passed, 0 failed**. Vite production build, Pint `--dirty --test`, and `git diff --check` passed. The normal Windows sandbox initially blocked esbuild parent-directory reads; the same build succeeded with the approved sandbox escalation. No live browser/Meta receipt or production deployment is claimed.

## Meta Events Manager verification

1. In Events Manager select data source/Pixel `1402377402105823`, open Test Events, and obtain the server test code. Put that code in the server environment, rebuild config cache, and restart workers.
2. Confirm existing production currency is AED. Open the storefront through the browser-test option, with browser tracking allowed and blockers disabled for this test. Check a PageView from Browser. No server PageView is expected.
3. Visit a real product detail page. Inspect ViewContent from Browser and Server. Compare its ID, SKU, currency and current displayed price. Open a product preview and verify another real view; hovering/prefetching alone must not create one.
4. Add quantity two of a product/variant. Verify AddToCart with quantity two and its actual current price. Attempt an invalid/out-of-stock addition; it must not produce a successful AddToCart. Updates/removals must not produce another addition event.
5. Open checkout with a nonempty cart. Inspect InitiateCheckout products, quantity, currency and the server shipping quote. Invalid checkout submission must not create Purchase.
6. Place an authorized COD test order. Verify AddPaymentInfo and Purchase, both Browser and Server, with matching IDs. Compare Purchase with the saved order total and SKU/quantity snapshot. Refresh the success page: only PageView should repeat.
7. With the existing MyFatoorah test configuration, create an online order. Before payment verification, expect AddPaymentInfo server-side and no Purchase. A failed/cancelled payment must not produce Purchase. Complete a successful test payment and return: expect Purchase after verification plus the eligible browser copies.
8. Expand each business event's details and compare Browser `eventID` with Server `event_id`, and their event names. Inspect Events Manager's deduplication/coverage diagnostics after processing. Two received transport copies should correspond to one logical conversion. Repeated refreshes, duplicate verified callbacks and running delivery recovery again must not introduce a new Purchase ID.
9. Confirm event match fields are populated where provided and there are no diagnostic complaints about hashing, currency or identifiers. Verify CAPI token is absent from HTML, cart/preview responses and browser bundles.
10. Clear the server test code, rebuild config cache and restart workers. Confirm regular production events separately; local HTTP fakes are not proof of Meta acceptance.

Meta's documentation pages returned HTTP 429 during implementation. Protocol details were cross-checked against Meta's official SDK [user-data model](https://github.com/facebook/facebook-php-business-sdk/blob/main/src/FacebookAds/Object/ServerSide/UserData.php), [normalizer](https://github.com/facebook/facebook-php-business-sdk/blob/main/src/FacebookAds/Object/ServerSide/Normalizer.php), and [API version configuration](https://github.com/facebook/facebook-php-business-sdk/blob/main/src/FacebookAds/ApiConfig.php). See also the official [deduplication guide](https://developers.facebook.com/docs/marketing-api/conversions-api/deduplicate-pixel-and-server-events/).

## PDF requirements checklist

- [x] Configurable client Pixel ID and nonblocking public-storefront base code, PageView and noscript fallback.
- [x] ViewContent, AddToCart, InitiateCheckout, AddPaymentInfo and Purchase integrated with actual store actions.
- [x] Browser plus CAPI for the five requested business events, subject to browser return/availability.
- [x] Shared event name/ID and durable Purchase idempotency.
- [x] Real SKUs, contents, quantities and product/order values.
- [x] Production AED requirement supported through existing currency configuration; local MAD discrepancy identified and owner confirmation recorded.
- [x] Purchase only after committed COD creation or verified online payment, using final order data.
- [x] Available legitimate matching fields normalized/hashed; placeholder data excluded.
- [x] CAPI secret remains server-side; PDF credential not embedded.
- [ ] Live Meta receipt, match quality and deduplication confirmation: requires deployed credentials and Events Manager.

## Files

Created:

- `app/Console/Commands/DeliverMetaEvents.php`
- `app/Http/Controllers/MetaProductViewController.php`
- `app/Jobs/SendMetaEvent.php`
- `app/Models/MetaEvent.php`
- `app/Services/MetaConversionsApiService.php`
- `app/Services/MetaCustomerData.php`
- `app/Services/MetaEventData.php`
- `app/Services/MetaTracking.php`
- `config/meta.php`
- `database/migrations/2026_09_19_000000_create_meta_events_table.php` (only migration; no order schema changes)
- `resources/js/meta-tracking.js`
- `resources/views/partials/meta-pixel.blade.php`
- `tests/Feature/MetaTrackingTest.php`
- `tests/js/meta-tracking.test.mjs`
- `docs/meta-tracking.md`

Modified:

- `.env.example`
- `app/Http/Controllers/CartController.php`
- `app/Http/Controllers/CatalogController.php`
- `app/Http/Controllers/CheckoutController.php`
- `app/Http/Controllers/Payment/MyFatoorahController.php`
- `app/Providers/AppServiceProvider.php`
- `app/Services/Payments/PaymentStatusService.php`
- `bootstrap/app.php`
- `resources/js/storefront.js`
- `resources/views/layouts/store.blade.php`
- `resources/views/partials/product-quick-view-content.blade.php`
- `routes/console.php`
- `routes/web.php`

The Vite build also regenerates ignored `public/build` artifacts for deployment. No production database, actual `.env`, payment status rule, price calculation, cart behavior, or visual design was changed.
