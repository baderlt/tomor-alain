# Phase 8: staged multi-country orders

This feature writes **real order and inventory rows in the staging database** for a simulated cash-on-delivery purchase. Keep it off outside a private, isolated test environment. Never point a preview at the production database, payment credentials, notification recipients or a shared production queue.

## Enable in a disposable environment

1. Start with synthetic data and its own application key, sessions, cache and database. Test a backup **restore** before applying any changes to a database with history.
2. Apply the normal migrations on the disposable database. The Phase 8 migration adds two nullable snapshots, no defaults and no historical backfill. Check expected DDL locking/time on a representative copy before considering any later deployment.
3. Enable the existing multi-country, catalog, cart and dynamic checkout preview flags, then set `STORE_MARKET_ORDER_PREVIEW=true`. The feature defaults to false and is hard-disabled in production even if these flags are set. Refresh any environment-specific cached config after changing it.
4. Use a supported, active country with valid shipping and enabled COD. Select it explicitly, add synthetic merchandise, confirm the delivery destination and review the quote. A foreign contact phone does not change the delivery market. Submit once; submitting the same reviewed form again from its original session returns the original receipt, not a second order.

## What the receipt means

The server prices the selected product or exact variant, compares it with the reviewed quote, checks the shared stock and writes the order, lines and stock changes in one database transaction. AED/QAR use 2 decimals, OMR uses 3. The subtotal on the receipt is **after discounts**; the displayed discount explains the gross-to-net difference and must not be subtracted again. COD has no simulated fee. Unavailable items or outdated prices/availability require another review, not an automatic substitution.

Line snapshots record original IDs, SKU and pricing provenance. Locally priced and converted lines are distinguished; converted lines include the rate used. The order snapshot keeps confirmed delivery/contact and payment-policy facts but no gateway credentials. The private order snapshot is encrypted using the application's key; existing order columns still contain the legacy operational contact fields. Restrict database, backup, application-key and admin access accordingly. Configure staging logging/profiling to avoid request bodies and credentials. Do not share review forms or tokens. Public legacy order-success URLs are not receipts for these staged orders.

A submitted key is bound to its session and approved review. A completed retry does not decrement inventory again or clear a newer cart. Dropping a staged order or changing a generic status is **not** an inventory-restoration operation. For definitive staging closure use the guarded [reservation close procedure](storefront-market-stock-closure.md). Existing unpaid failed Tabby release policy is unchanged; no general cancellation-restock policy has been introduced.

## Switch off and verify

Set the order preview flag back to false and refresh cached config. This disables new staged orders, not the persisted history. The migration refuses to drop either snapshot field while snapshots exist; do not delete records to circumvent that protection. Online gateways, customer notifications, commercial release and production activation are **not** part of Phase 8.

HTTP and database regressions live in `MarketOrderSnapshotsTest`, `MarketOrderSafetyBoundaryTest`, `MarketOrderSchemaTest` and `MarketOrderAmountsTest`. The separate `tests/Integration/Run-MarketOrderConcurrency.ps1` harness uses a disposable local MySQL data directory to check parallel last-unit purchases, duplicate requests and transaction rollback. Normal unit tests do not prove production capacity or live gateway readiness.
