# UAE Tabby / Tamara: compatibility boundary

| Flow | What is available |
| --- | --- |
| Existing UAE checkout, with market checkout disabled | Existing Tabby/Tamara integrations, subject to their original AED eligibility, merchant settings, range and required customer details. Historical orders continue to use their own existing return, callback and reconciliation paths. |
| New market checkout (AE, QA, OM) | Do not display or offer BNPL or map it to MyFatoorah/COD. A legacy toggle or per-country setting alone is not a new payment capability. No evidence here of QA/OM merchant approval. |
| Live deployment | This note changes no provider configuration or release flags. Test-mode credentials and simulations do not establish production acceptance. |

**Why not redirect to the old checkout?** The market checkout confirms the delivery currency and obtains a method-specific reviewed order snapshot; its writer creates the order and reserves shared inventory. The legacy checkout would obtain its own price, surcharge and order identity and uses a different reservation/retry lifecycle. Reopening that checkout after a staged order cannot safely promise one order, the previously reviewed fee or one stock decrement. Conversely, simply passing a new order to the original gateway misses the confirmed customer fields, merchant limits, method-specific fees and callbacks that the original path enforces. Keep any unfinished option both off screen and out of the eligible payment methods on the server.

**Acceptance before enabling either provider on the new path:**

1. Designate an AE merchant/account, provider environment and AED settlement eligibility for that provider. Obtain its sandbox configuration privately; do not copy live/global credentials into a demo. Confirm merchant limits, fields, current fees and rounding. Qatar/Oman require separate eligibility, not a currency rename.
2. Map the new AE contact/address and the provider-specific required customer fields, including valid Tabby email where required. Apply actual contractual amount limits to the reviewed method-specific total. Preserve regular/discounted line prices, exact surcharge, shipping and total on one immutable order.
3. Create that order/reservation exactly once. Use a durable, post-commit provider attempt tied to that order and merchant; do not call the legacy order creator, reserve stock again or call a provider from within a database transaction. Support cancellation, expiry and indeterminate results with the correct one-time stock/reconciliation behavior for each provider.
4. Bind each provider’s callbacks, status/retry and capture to that exact order, account, AED total and immutable reference. Preserve the legacy handler for old orders; never settle or capture a staged order through the historical-order route. Verify out-of-order delivery, duplicate events, failure then retry and manual reconciliation separately for Tabby and Tamara.
5. With the approved staging merchant, test a UAE checkout through each provider's own hosted sandbox, including success, rejection, cancellation, capture/expiry and retry; verify the same stock, fees, currency and order reference. Confirm QA/OM remain closed before considering production activation. Real acceptance requires separate authorization; no live or sandbox provider requests were made in this audit.

**Offline coverage:** `BnplPaymentTest` checks the existing UAE flow and its original fees, statuses, required fields and callbacks. `MarketPaymentFlowTest` checks the new checkout does not advertise alternate handlers, including when old UAE merchant settings are configured, and that existing historical BNPL orders are not misclassified as market attempts.
