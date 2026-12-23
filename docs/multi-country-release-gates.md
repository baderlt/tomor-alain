# Multi-country release handoff (Phase 12)

**Status vocabulary:** `local verified` ≠ `staging accepted` ≠ `production authorized`. A green test run or working UAE integration is not proof that a new-country charge or WhatsApp delivery works. Record the exact Git revision + local changes, date, operator, environment and pass/fail/skip count alongside each result. Never include tokens, contact numbers, addresses, payment bodies, DB dumps or private GeoIP files in Git or tickets.

## 1. Reproducible local checks
From a clean candidate copy. The regular test suite uses SQLite in memory, isolated fake transports and no production data. Do not run tests on a shared PDO connection. Test PHP directly, not via a launcher that drops PHP flags:

```sh
php -d post_max_size=128M -d upload_max_filesize=50M -d memory_limit=256M tests/Integration/ReleasePhpRuntime.php
php -d post_max_size=128M -d upload_max_filesize=50M -d memory_limit=768M -d xdebug.mode=off vendor/bin/phpunit --do-not-cache-result
npm run build
composer --no-plugins audit --locked
npm audit --package-lock-only --ignore-scripts
```

Use `composer install` and `npm ci` from the **tested locks**, not `update`/unrestricted `audit fix` during deployment. Record all advisories, separate runtime/dev, fix or block/explicitly accept each. Do not publish a blanket security certification. Optional Imagick skips require recording; verify native image decode/encode for whichever engine will serve production.

PHP runtime checker is read-only and does not even load Laravel or .env. Without overrides, failures must remain visible. On the development Windows CLI an invalid `post_max_size=M` and 128M memory were observed. The `-d` settings above fix the test process, not the server. Existing `public/.user.ini` declares 50M upload, 128M POST, 256M memory; PHP CLI does not use it. Check the actual FPM/Apache pool, GD/WebP, effective max-file count/timeouts and reverse-proxy body limit on staging; test a legitimate upload and controlled rejection in staging. Do not publish phpinfo().

Windows with WAMP MySQL 8.x (pass `-MySqlBase` for a different install):
```powershell
.\tests\Integration\Run-MarketOrderConcurrency.ps1 -Suite Release
.\tests\Integration\Run-MarketOrderConcurrency.ps1 -Suite Order
.\tests\Integration\Run-MarketOrderConcurrency.ps1 -Suite Payment
.\tests\Integration\Run-MarketOrderConcurrency.ps1 -Suite Notice
```
Each starts its own loopback daemon in a random disposable datadir, not the installed store database. Release seeds a pre-country schema with synthetic AED + older non-AED orders and lines with variants; snapshots seven original tables, performs a real logical backup/restores it into a second empty schema, applies market migrations to both and compares legacy rows/precision/identities/stock. Checks no automatic country backfill and refuses a downgrade that would round thousandths. It does **not** measure a production-size lock window or guarantee host-specific recovery time.

Current initial dependency evidence and the unpromoted PHP candidate: [dependency review](release-dependency-review.md).

## 2. Staging acceptance on the deployment stack (Codex/operator)
Use private, authenticated staging with a distinct app key, DB user/database, host, Redis key namespace/session cookies/queues, no production credentials or queue subscribers. Use synthetic data; any separately authorized sanitized production-sized clone must not contact buyers or live API endpoints. No automatic configuration changes on a real server.
1. Verify stage hostname, environment, APP_DEBUG=false, DB name/runtime version and cache/queue/session isolation with the operator. Restore to a new empty schema, not over any source. Have the operator test a protected DB backup (plus separately managed file storage and APP_KEY escrow) and perform a full restore. Restrict and expire backup artifacts; a dump on its own is not evidence of recovery.
2. Evaluate project PHP/Composer platform requirements with `composer check-platform-reqs --no-dev`. Check disk space, InnoDB table sizes, replication and active writes; on representative staging first run `php artisan migrate:status`, review SQL using `php artisan migrate --pretend`, then time the actual restore + `php artisan migrate --force` **on the verified staging clone only**. Migration 000200 widens five order and two line monetary columns on MySQL; it does not run on SQLite. Measure locks/time under representative load. Compare old order IDs, original currency (including unknown/legacy values), counts and exact sums grouped by original currency, per-order line amounts, payment statuses, product and variant stock before/after. Keep a ledger of mismatches; one unexplained change blocks promotion.
3. Keep the existing Redis. Verify live driver, key separation, cache invalidation after one country's price/FX change, TTL, session locking and two old/new tabs; restart a staging worker and verify queue recovery/no duplicate. Inspect CDN/reverse proxy private/no-store handling for per-country HTML; static hashed assets remain cacheable. Test curated catalog and price-sorted/filtered searches with realistic cardinalities at low and target concurrency; capture p50/p95/p99, errors, memory and SQL counts; compare to the preceding release and agreed limits. Small-fixture query counts are not load tests.
4. Keep IP detection OFF unless a verified origin chain or installed/updating private GeoLite2 DB is available. Check explicit selection → verified IP → supported URL → AE fallback + RTL/LTR; no GPS permission for initial country choice. See [country context](storefront-country-context.md). Where available in the candidate, `php artisan storefront:market-preflight --require-redis --require-auto-country` checks config only; omit the optional geo requirement when intentionally disabled. Never copy updater/license credentials into the application or commit .mmdb.
5. Exercise native browser checkout for all three matching markets **and** mixed phone prefix/delivery country, stale tab, unavailable item, mobile and desktop, and supported locales. Check original storefront visual baseline, empty cart and multi-digit currency formatting; no redesign required. Tax/price rounding and stock on saved receipt must match reviewed amounts. Confirm one remaining unit cannot produce two orders.
6. For merchant and Twilio acceptance, see [payment preview](storefront-market-payment-preview.md) and [notification preview](storefront-market-notification-preview.md). Staging simulation alone never proves payment settlement or handset delivery. Confirm acquiring merchant/country support, native currency/rounding, session-independent callbacks, exact order/merchant/amount match, duplicates/late delivery, ambiguous-send reconciliation, approved recipients and template language. Keep disallowed methods unavailable, tickets and metrics free of PII. Obtain explicit authorization before any provider call or real message. **Do not point a simulator at live credentials**.
7. Record the worker/scheduler queue name and cadence, failed-job/backlog monitoring, thresholds/owner and alert path; verify remediation using synthetic jobs. Verify legacy UAE recipient/template/checkout still work with country flags off. No trial checkout should generate real Pixel, notification, email or payment.

## 3. Rollout and backout
All `STORE_MARKET_*_PREVIEW` flags start OFF. Private preview routes are not a production launch switch. Do not set APP_ENV=staging on a public production store to enable them. Preserve the UAE legacy path; enable a new live integration only under its documented code-specific gate after review, explicit authorization and market-by-market acceptance. Preview code must not consume live inventory, funds or queue messages. Keep QA and OM unavailable for real commerce until all blockers for the specific market are cleared.

If there is a regression: stop admitting new market attempts; isolate/stop only new queues as necessary (not the existing UAE worker), preserve in-flight attempts/outbox ledgers, restore prior app config/release compatible with the expanded schema and reload workers through the deployment process. **Do not blindly migrate:rollback, truncate, or restore an old dump over new orders.** Guarded down migrations refuse populated history and fractional amounts. If real writes occurred, reconcile payments/orders/inventory first. A full DB restore is an explicitly approved disaster-recovery operation with tested replay/data preservation, not a routine code rollback.

Before signing off, record separately: local suite, build, MySQL rehearsal/concurrency, actual Redis/runtime, backup restoration time, network/CPU/load evidence, merchant authorization and notification delivery. If an environment or approval is missing, say **not verified / blocked**, not “passed”.