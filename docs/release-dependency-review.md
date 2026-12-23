# Release dependency review, 2026-12-23 — local evidence

The current JavaScript lock was verified with a fresh, isolated `npm ci --ignore-scripts`, two Vite production builds, four Node unit tests, and a timestamped npm advisory lookup (no reported advisories). The previous lock had nine flagged build/dev packages; `npm audit --omit=dev` was already clean. The manifests and existing local installations were not altered. Rebuild from the checked-in lock in the next clean release.

**Composer candidate, not an approved deployment lock.** The incumbent lock's online audit flagged 15 packages, including runtime Laravel and Symfony. An isolated, same-major solver produced a candidate with no known advisories; the install/test gate requires an ordinary authorized upstream/vendor cache. Never replace the production lock with uninstalled and untested metadata. A clean advisory scan is not a full security assessment. If this file is read later, repeat the audit and look at the actual committed lock and test results rather than assuming these counts or versions remain current.

Candidate versions (older → candidate):
- Laravel framework 13.16.1 → 13.49.0; prompts 0.3.18 → 0.3.29; Pint 1.29.3 → 1.33.0.
- Guzzle 7.15.5 → 7.19.1; guzzlehttp/psr7 2.13.1 → 2.13.8; promises 2.5.3 → 2.6.2. A preliminary solver moved to Guzzle 8 and was **rejected**.
- Symfony error-handler 7.4.8, http-foundation 7.4.13, http-kernel 7.4.13, mailer 7.4.12, mime/routing/yaml 7.4.13 → **7.4.27** for each. New dependency symfony/polyfill-time 1.42.0.
- CommonMark 2.10.0 → 2.11.1; Flysystem 3.34.0 → 3.36.0; Carbon 3.13.0 → 3.16.1; phpdotenv 5.6.3 → 5.8.1; phpoption 1.9.5 → 1.10.0; graham-campbell/result-type 1.1.4 → 1.2.0.

On a **separate clean local/staging copy** with a confirmed database guard, no merchant/Twilio credentials, a private disposable SQLite DB and no production queue:
```sh
composer --no-interaction --no-plugins update 'guzzlehttp/guzzle:^7.15' 'guzzlehttp/psr7:^2.13' 'guzzlehttp/promises:^2.5' laravel/framework laravel/pint league/commonmark league/flysystem nesbot/carbon symfony/error-handler symfony/http-foundation symfony/http-kernel symfony/mailer symfony/mime symfony/routing symfony/yaml vlucas/phpdotenv --with-all-dependencies --minimal-changes --no-install --no-scripts
composer --no-plugins audit --locked
composer --no-interaction --no-plugins install --prefer-dist --no-scripts
composer check-platform-reqs
npm ci --ignore-scripts
npm run build
node --test tests/js/meta-tracking.test.mjs
php -d post_max_size=128M -d upload_max_filesize=50M -d memory_limit=768M -d xdebug.mode=off vendor/bin/phpunit --do-not-cache-result
```
The resolver can change over time. Compare the candidate lock, review any extra packages/different versions or major changes, then run the [additional isolated MySQL and staging release checks](multi-country-release-gates.md). Only promote a clean, reproduced lock after tests and an explicit release decision. Do not embed credentials in Git, curl commands, build logs or tickets; do not use an arbitrary package mirror.