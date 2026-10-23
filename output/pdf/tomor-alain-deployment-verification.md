# TOMOR ALAIN deployment documentation verification

Reviewed: 21 October 2026 (Africa/Casablanca).

## Deliverables and scope

- Revised complete PDF: 43 pages, bookmarks, both Arabic templates embedded as attachments.
- Separate UTF-8 template files retain the logical Arabic text and literal {{n}} placeholders for copy/paste.
- Initial production policy: COD active; MyFatoorah, Tabby and Tamara inactive, with all source integrations/migrations/routes/Admin controls retained.
- No application source edits, deployments, live credentials changes, Twilio sends, template submissions, sender registration or live webhook registration.
- No original client `.env`, private data, customers, orders or credentials were read/copied into the test environment.

## Test execution and results

PHP 8.3.6; PHPUnit 12.5.30. A copied application and dependencies ran in a disposable workspace under `tmp/deployment-review`. It used a newly written dummy `.env`, SQLite `:memory:`, array cache/sessions and fake provider responses. Existing tests also have a guard refusing any database other than testing SQLite `:memory:`. Windows sandbox `is_readable` checks initially prevented PHPUnit bootstrap; execution was approved outside that sandbox for this isolated test copy only.

Existing focused tests (52):

- `TwilioWhatsAppNotificationTest`: 8 passed.
- `BnplPaymentTest`: 31 passed.
- `MyFatoorahPaymentTest`: 12 passed, 1 failed.
- Existing failure: `test_checkout_defaults_to_cod_and_renders_compact_payment_choices`, line 240. The assertion expects the MyFatoorah logo URL absent from checkout HTML; the current rendered page contains that URL. It remains unresolved; the review did not change source UI/payment behavior.

Added review-only checks (final run): 2 passed / 38 assertions.

1. COD-only checkout choices and home/quick-popup active-method collections; forged POSTs choosing disabled MyFatoorah, Tabby and Tamara are rejected with zero orders, unchanged stock, no jobs/provider requests.
2. First COD checkout plus duplicate POST creates one order, decrements stock once, and queues one mail-queue WhatsApp confirmation plus one email job. Consuming the captured job handler twice produces one fake Twilio request and one durable delivery record. The payload has precisely variables 1-9, correct COD translation, generated `client_...` name and Admin URL.

Aggregate unique checks: 53 passed, 1 existing UI assertion failed. The final two review tests passed after correcting two review-harness issues (QueueFake return type and an overly broad HTTP fake). Those harness issues were not application defects. The full focused suite was not rerun because application source was unchanged and only the isolated review test required repair.

Commands (executed in the isolated test copy):

```powershell
& 'C:\wamp64\bin\php\php8.3.6\php.exe' -d post_max_size=128M -d xdebug.mode=off vendor\bin\phpunit --do-not-cache-result tests\Feature\TwilioWhatsAppNotificationTest.php tests\Feature\BnplPaymentTest.php tests\Feature\MyFatoorahPaymentTest.php tests\Feature\DeploymentLaunchContractTest.php

# Final review-only run after harness repair:
& 'C:\wamp64\bin\php\php8.3.6\php.exe' -d post_max_size=128M -d xdebug.mode=off vendor\bin\phpunit --do-not-cache-result --log-junit REVIEW_OUTPUT_PATH tests\Feature\DeploymentLaunchContractTest.php
```

No real Redis/Supervisor server, actual WhatsApp/SMTP delivery, approved templates or provider sandbox/live callbacks were exercised. The job handler consumption was simulated locally; it does not establish physical device or automatic production worker success. The PDF includes explicit live acceptance steps.

## Findings

1. Tabby webhook registration constant targets the original `baynounh.com` domain (`TabbyWebhookRegistration.php:14`). Correct/review the new-client URL before future Tabby registration; keep Tabby disabled meanwhile. This does not block COD launch.
2. COD and MyFatoorah customer names are generated `client_` identifiers in `CheckoutController`, not the optional submitted human name. Templates/examples reflect this.
3. `twilio_content_sid` is optional in source validation; blank uses a free-text fallback. An approved matching confirmation HX SID is an operational launch requirement for unattended notifications outside the service window.
4. Source delivery status `sent` records API acceptance and Message SID, not final delivery. No Twilio StatusCallback receiver exists in the inspected routes. Check the actual phone and Twilio Messaging Logs.
5. `uncertain` suppresses automatic resends to avoid duplicate notifications. Provider-log reconciliation is required after ambiguous network outcomes.
6. Tamara callback requires equal query `tamaraToken` and Bearer JWT, valid HS256 signature and future expiry. Prove compatibility with the client's provider sandbox before enabling it; no authentication was weakened.
7. One existing MyFatoorah logo-visibility test fails, as above. Review intended presentation and the test before online activation.
8. Browser Web Push/VAPID/Admin PWA implementation was not found by targeted app/config/routes/frontend checks; Redis does not add it.

## Manual prerequisites before COD production launch

- Client-owned domain/VPS; separate DB, APP_KEY, administrator, SMTP, brand and future merchant/tracking credentials.
- Approved production WhatsApp sender in the client account/isolated subaccount; administrator opt-in and real +971 recipient.
- Approved Arabic Template A and correct HX SID saved in the existing Admin form. Template B is supplied for later online failures; configure its approved HX SID before relying on that event.
- HTTPS; Redis persistence and memory monitoring; Supervisor consuming `mail,default`; existing Meta scheduler installed once.
- COD enabled and all online methods disabled. Verify first new COD order reaches the actual administrator without running a manual worker.
- Daily backup, encrypted offsite copy, monitoring and a successful isolated restore rehearsal.
- When online gateways are later requested: provider onboarding, credential/region/currency/limit configuration, real sandbox callbacks and controlled live acceptance; preserve existing payment history and routes.

## PDF/document validation

- All 43 pages rendered to PNG and visually reviewed, including Arabic joining/direction, placeholders, examples and dense command pages.
- Headless Chromium's layout measurements verified no page body overlapped its footer; no font shrinking was needed.
- Reopened with pypdf: 43 pages, 43 bookmarks, 2 embedded UTF-8 template attachments.
- Literal placeholder sequence checked: Template A 1-9; Template B 1-8, each exactly once. UTF-8 companions have no hidden direction-control characters.
- Updated the backup EXIT trap so failure to resume the worker/application is reported instead of silently ignored.
- No infrastructure commands were executed against Ubuntu. The guide requires live service, backup and delivery verification.

## All inspected project files

Entries include files inspected in full or by relevant line/search. Merely copied vendor dependencies are not all claimed as inspected. SHA-256 identifies the source snapshot used in this review.

- `C:\Users\DELL 7420\Desktop\tomor-alain\composer.json`
  SHA-256: `bbd8aaddb69d549e4830d14d6ad621cd890f3efb3c3c84692dacbc2c04dbabcd`
- `C:\Users\DELL 7420\Desktop\tomor-alain\composer.lock`
  SHA-256: `f9c828dedc88755a8fa7f22635fb8f0472ba24036ed803770bcb3b9e12bee33e`
- `C:\Users\DELL 7420\Desktop\tomor-alain\package.json`
  SHA-256: `e951197877a961896ed58c89474976d6cf4d6a8159948776776b4d7ed970d9b0`
- `C:\Users\DELL 7420\Desktop\tomor-alain\phpunit.xml`
  SHA-256: `493369cfb7feea104da4bec214c2cc6526ca2f1b9d937c50a2961fc59cb61aaf`
- `C:\Users\DELL 7420\Desktop\tomor-alain\bootstrap\app.php`
  SHA-256: `1a571f55658f013968ac1118f030a4d06b222389cab70842dd1463457925b045`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Http\Controllers\CheckoutController.php`
  SHA-256: `130c5dd2795e199a9152f00fd17cc713185d93b732c98f9197e59f1e451b822b`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Http\Requests\CheckoutRequest.php`
  SHA-256: `765751e4b11b6ae674ecc1817c3b86513ab8f3a55fc97ae178cd66cf9880d7ef`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Http\Controllers\Admin\SettingsController.php`
  SHA-256: `4b204d4f167557b0f333ded856048de6eed1b2e257fa62c25ff1a0d93d1a1810`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Http\Requests\PaymentSettingsRequest.php`
  SHA-256: `0a01ca5007af0d898c0d1747c90452f91c3f5481df0c91ea576a135ecb457bfd`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Http\Requests\NotificationSettingsRequest.php`
  SHA-256: `922f122f5cb0c8237081eedd7f03db548d1e94939e80a8a18461a9d6cb66b59d`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Http\Requests\MailSettingsRequest.php`
  SHA-256: `018b7cf99a540eabce43c2fb8d6c9e6ac8ca4995a9672d79c0b82a03a60317c1`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\OrderService.php`
  SHA-256: `059961ab4824cc7b9765919a1712677a5243d9d30133f4a8eeaccf1494570218`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\PaymentManager.php`
  SHA-256: `6e08c31769231e9bb3f0a8a130b163a3524cfed4cdf036ae6004036f6ff244c1`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\StorefrontPaymentMethods.php`
  SHA-256: `88198b4c1acd72097c77fe478462c4736bce23df7b95deb85556fe72d51c8f67`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\AdminOrderNotificationDispatcher.php`
  SHA-256: `5da5d269b27a73d227feb4e0dd1e4ab0688678bbabebc9709ceaed15f9a2fb37`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\AdminOrderNotifier.php`
  SHA-256: `4246624bc54a7e8867bce73770b817c57448636e23317a6199a7b60d146887ba`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\MailConfigurationService.php`
  SHA-256: `71a7b0c5860900bd6f6bf34250a17d5928f3e444081120a11cc5d780e832b2f6`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\Notifications\TwilioWhatsAppService.php`
  SHA-256: `5f4016345e1d78001f2f0332481646aca4cfce9d0403cd6098cef62316e1109f`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Jobs\SendAdminWhatsAppOrderNotification.php`
  SHA-256: `25482e50c46331ab26290f316507c76131d3242ff29402517eaa57db35568eba`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Jobs\SendAdminOrderNotification.php`
  SHA-256: `6bf754d0176e86f7346374a3125ece383881878c2865e89724b87c165ed5712d`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Models\PaymentMethod.php`
  SHA-256: `0f92a95f45ef693e7847e88ccb4770efcc55753e5010d59a3356849b2e5490e1`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Models\NotificationChannel.php`
  SHA-256: `4c1be154c051d431948b9d43af6363cb6a6d221ea2a8b20f7b50248f8147b651`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Models\OrderNotificationDelivery.php`
  SHA-256: `81a4018c6ff8fce37cd794dc96930faa06fc781b8b2001261fd81434033f8873`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Models\Setting.php`
  SHA-256: `7297e7c00e5fed9ce948864350e055575f10fad0ab7b40630156f3410165bffa`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Models\User.php`
  SHA-256: `1c21bd9fccc79f72d3751a9314262e45cb8e28afacd28ab6c29b9836e04cc541`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Models\Page.php`
  SHA-256: `344439becab61e5e5d9eaeabb5e28731d0d8a024f6a84ec523773febacdee512`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Models\HomepageSection.php`
  SHA-256: `94d1981c3bdd82f930e47f96fdd09ea3f0c70a733ba48f28e5de844783981f4e`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\Payments\CashOnDeliveryGateway.php`
  SHA-256: `8c5e708a163ec286bd53939b168a2816c3a9e4556c494203c6613cfaf72187fc`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\Payments\MyFatoorahService.php`
  SHA-256: `04b2d2f721917d8d8d8ed80edcc4701158b171b21b2489abbcc2af0b03b5c11c`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\Payments\MyFatoorahGateway.php`
  SHA-256: `25e307178a1d13e62c12be781f210954c270ca4b586dc5d93e9f9536c9b31bb7`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Providers\AppServiceProvider.php`
  SHA-256: `2483276f6633534edc63c2c173f48827ed28f0d18cccd775919386e3992c3214`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\Payments\TabbyService.php`
  SHA-256: `87adf94f2e86b0069338c7a40bb8578d3b0d864146a597179008b9082ef08b20`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\Payments\TamaraService.php`
  SHA-256: `a16bd55868622511bd53c808468c54ee2a97dad88d481469fdd9f05dd879535f`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\Payments\TabbyWebhookRegistration.php`
  SHA-256: `06652205e09d136a1b1e957c2fb30cebc9d69af968d9678a72821cfb56939754`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Services\Payments\PaymentStatusService.php`
  SHA-256: `c9b12719199b01338361fec71dd661d4f621c1c0d6ddceea026cff43141e36c1`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Http\Controllers\Payment\MyFatoorahController.php`
  SHA-256: `631a8efb13841c2bda747b4e3c0471adc29fb0faf9aba54c13f0c49b75f3429c`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Http\Controllers\Payment\BnplController.php`
  SHA-256: `5ec4bcc002c24cfd7e676a4b7e883548c1ad722d35ae1bc99cd0808af0c21779`
- `C:\Users\DELL 7420\Desktop\tomor-alain\app\Console\Commands\DeliverMetaEvents.php`
  SHA-256: `d9d9869b8f80f6aa0a798ee32a91d654d3c431f676bfc2b4b98a6d453c16efaa`
- `C:\Users\DELL 7420\Desktop\tomor-alain\config\queue.php`
  SHA-256: `6101774da7c8b79af46d0028f2b8b31a484c3f7eda10b76e5b27b6093ad364a4`
- `C:\Users\DELL 7420\Desktop\tomor-alain\config\database.php`
  SHA-256: `0afd3289f99429af3d56001d8f73a35f3dbff6ef909386aee362e7e8f0036782`
- `C:\Users\DELL 7420\Desktop\tomor-alain\config\mail.php`
  SHA-256: `c43ff49a31c5f32ce21eb7159f2a4b3cd2f4074eaed5838d265646dbfedd3474`
- `C:\Users\DELL 7420\Desktop\tomor-alain\config\logging.php`
  SHA-256: `299ec1ba5b5a803c8e20f666ae7628e442e856cc2ff7ac9e2adb17b97e8ad63b`
- `C:\Users\DELL 7420\Desktop\tomor-alain\config\filesystems.php`
  SHA-256: `ba7060d7a23e490c3ce830656f6d24ad3ccf5b868e3293f2a12e411959dc5635`
- `C:\Users\DELL 7420\Desktop\tomor-alain\routes\web.php`
  SHA-256: `54fd0c1a142fdace9a2ff41ff9bc0b53a11955d23f06fad24032f7699ad82a63`
- `C:\Users\DELL 7420\Desktop\tomor-alain\routes\console.php`
  SHA-256: `c652f6dca6a8df115f39eac75215edbf11d992deae8a16685825d0ece331eb72`
- `C:\Users\DELL 7420\Desktop\tomor-alain\resources\views\admin\settings\edit.blade.php`
  SHA-256: `ffd7532181e6b5257588cd51c5c8093115e5ffed56c43224435da5006af51497`
- `C:\Users\DELL 7420\Desktop\tomor-alain\resources\views\store\checkout.blade.php`
  SHA-256: `8b183c8d43c59886e8415783bcfe8c91c23b13cb85d051b8f4619c93d94db9af`
- `C:\Users\DELL 7420\Desktop\tomor-alain\resources\views\partials\payment-methods-strip.blade.php`
  SHA-256: `89738ff0b669b609ceb3464dfcf0c708550850d00cfaca2091def6e6adea7caa`
- `C:\Users\DELL 7420\Desktop\tomor-alain\lang\ar\admin.php`
  SHA-256: `d0e4c5b52b15035b49205e3376e6c441c843608d00d686fd820db45ef8dbf6e9`
- `C:\Users\DELL 7420\Desktop\tomor-alain\lang\ar\store.php`
  SHA-256: `9864b3c40d2e19240f34f5941559df8c7336c10a5aa9f2cc811a30d6b634608d`
- `C:\Users\DELL 7420\Desktop\tomor-alain\database\migrations\2026_08_26_020000_create_notification_channels_and_deliveries.php`
  SHA-256: `c0ff24f18b784d733a0f75c2139db57672a973b7815f2ce3e418b922cc95cb79`
- `C:\Users\DELL 7420\Desktop\tomor-alain\database\migrations\2026_09_24_000100_add_bnpl_payment_methods.php`
  SHA-256: `10960c3d59e8802ef49f788864ef729b4befb932110c933b8c6508fa04993ce0`
- `C:\Users\DELL 7420\Desktop\tomor-alain\database\migrations\2026_08_25_000700_add_myfatoorah_payment_support.php`
  SHA-256: `744445a0d95f707c24d6ab98f2033be8854c34bb6c5a78a30f3c6d8e819c4263`
- `C:\Users\DELL 7420\Desktop\tomor-alain\database\migrations\2026_06_20_000100_create_store_catalog_tables.php`
  SHA-256: `10a5d33adf90503ffb97a3afab4b351953b63bbcb83ef3870d84dee4e9f6f942`
- `C:\Users\DELL 7420\Desktop\tomor-alain\database\seeders\DatabaseSeeder.php`
  SHA-256: `75381d1189ffb24a21fc56131bbd7f188a3f3fbbae442c175650aaced3023a11`
- `C:\Users\DELL 7420\Desktop\tomor-alain\docs\performance-deployment.md`
  SHA-256: `21a15405e998d5a23800331eac24f64edd9a41d4bf4dd60832a7b984cbef07fd`
- `C:\Users\DELL 7420\Desktop\tomor-alain\vendor\laravel\framework\src\Illuminate\Foundation\Configuration\ApplicationBuilder.php`
  SHA-256: `fb1d37c5dec5a2097ac50076e19f75578a7380ccd54e7057b3f92665273d0bb9`
- `C:\Users\DELL 7420\Desktop\tomor-alain\tests\TestCase.php`
  SHA-256: `834b217f4b3c4d3a96d4855b21e430187aa4b7e06547ae828f48f9f64ad8c4bc`
- `C:\Users\DELL 7420\Desktop\tomor-alain\tests\Feature\TwilioWhatsAppNotificationTest.php`
  SHA-256: `f89561f8f7a3b6d8ee9fc318be6a6873da944bdf37b05a829b4ee510206efe1e`
- `C:\Users\DELL 7420\Desktop\tomor-alain\tests\Feature\BnplPaymentTest.php`
  SHA-256: `022ab765ec8527fd319b78928a337bb672263f4bc492e4b4f25304946c2f9a1c`
- `C:\Users\DELL 7420\Desktop\tomor-alain\tests\Feature\MyFatoorahPaymentTest.php`
  SHA-256: `980add252321485703cfd6f996a02c3cd7a9363feb9497ae9eff1121098f38ad`
- `C:\Users\DELL 7420\Desktop\tomor-alain\tests\Feature\StorefrontTest.php`
  SHA-256: `6a5273945c7d014da6a0027aad6d4f930d69fcd88dcfefe1212f4a62d60cb04e`

## Additional inspected/supporting paths

- `C:\Users\DELL 7420\.codex\attachments\94d08531-fb6c-4532-9d73-83c97541e6bb\Pasted text.txt`
- `C:\Users\DELL 7420\.codex\visualizations\2026\10\20\01a15a7d-7990-74d3-b91d-b34efdc979ce\build_deployment_pdf.py`
- `C:\Users\DELL 7420\.codex\visualizations\2026\10\20\01a15a7d-7990-74d3-b91d-b34efdc979ce\revise_deployment_pdf.py`
- `C:\Users\DELL 7420\.codex\visualizations\2026\10\20\01a15a7d-7990-74d3-b91d-b34efdc979ce\render_revised_pdf.cjs`
- `C:\Users\DELL 7420\.codex\visualizations\2026\10\20\01a15a7d-7990-74d3-b91d-b34efdc979ce\revised-layout-qa.json`
- `C:\Users\DELL 7420\.codex\visualizations\2026\10\20\01a15a7d-7990-74d3-b91d-b34efdc979ce\review-contract-results.xml`
- `C:\Users\DELL 7420\.codex\visualizations\2026\10\20\01a15a7d-7990-74d3-b91d-b34efdc979ce\DeploymentLaunchContractTest.php`
- `C:\Users\DELL 7420\Desktop\store-ecom\tmp\deployment-review\vendor\autoload.php`
- `C:\Users\DELL 7420\Desktop\store-ecom\tmp\deployment-review\vendor\bin\phpunit`
- `C:\Users\DELL 7420\Desktop\store-ecom\tmp\deployment-review\vendor\phpunit\phpunit\src\TextUI\Application.php`
- `C:\Users\DELL 7420\Desktop\store-ecom\tmp\deployment-review\vendor\phpunit\phpunit\src\TextUI\Configuration\Exception\BootstrapScriptDoesNotExistException.php`

The review-only test is retained outside the application; the disposable test tree is removed after validation. Source .env was not inspected.

## Official references consulted

- [Twilio Content Template Builder](https://www.twilio.com/docs/content/create-templates-with-the-content-template-builder)
- [Twilio template approval/category rules](https://www.twilio.com/docs/whatsapp/tutorial/message-template-approvals-statuses)
- [Twilio production sender](https://www.twilio.com/docs/whatsapp/self-sign-up)
- [Twilio Sandbox](https://www.twilio.com/docs/whatsapp/sandbox)
- [Twilio Messaging Logs](https://www.twilio.com/docs/messaging/features/messaging-logs)
- [Tabby webhook registration](https://docs.tabby.ai/pay-in-4-custom-integration/webhooks)
- [Tamara integration](https://docs.tamara.co/docs/direct-quick-start-guide)
- [MyFatoorah webhook documentation](https://docs.myfatoorah.com/docs/webhook-v2)
- [Laravel deployment](https://laravel.com/docs/13.x/deployment)
- [Laravel queues](https://laravel.com/docs/13.x/queues)
- [Ubuntu TLS](https://ubuntu.com/server/docs/how-to/security/obtain-tls-certificates/)
