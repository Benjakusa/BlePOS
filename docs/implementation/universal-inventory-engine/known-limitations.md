# Known Limitations and Follow-Up Items

## 1. Live MySQL / PostgreSQL Contention Verification
- Automated verification ran on SQLite `:memory:` per `phpunit.xml`.
- In this host environment, PHP 8.3.37 does not have `pdo_pgsql` installed and MySQL root/user credentials are not configured without elevated access.
- While SQL, `lockForUpdate()`, `insertOrIgnore()`, deterministic ascending `product_id` lock ordering, and `runWithDeadlockRetry()` are implemented for MySQL/PostgreSQL, true multi-connection lock contention tests must be run in CI or staging against MySQL/PostgreSQL.

## 2. Historical `avg_cost` Backfill Approximation
- Existing `inventory_stocks.avg_cost` values are backfilled from `products.cost_price` (latest known purchase cost) because pre-Phase-1 `stock_movements` lacked per-receipt unit cost snapshots.
- Movements created prior to deployment do not have retroactively recomputed `cost_total` values.

## 3. Manual Consumption UI on Retail POS Screen
- The backend (`PosController` and `StockConsumptionResolver`) accepts line-level `manual_consumptions` and `unit_id` overrides for `ConsumptionPolicy::MANUAL` products.
- However, the standard retail POS screen JS checkout widget has not been modified to add an interactive per-line manual ingredient picker modal, keeping the existing fast checkout UX untouched until a manual-consumption UI flow is requested.

## 4. Agrovet Module Direct Adjustments
- `AgrovetController` was updated to use `StockMovementType` and works with `InventoryService` weighted average costing and idempotency, but still invokes `adjustStock()` directly rather than expanding service recipes via `StockConsumptionResolver`.

## 5. Pre-Existing Repository Test & Style Baseline
- Unrelated pre-existing test failures/errors remain untouched on `main` (e.g., `TenantContextMissingException` in `PosMpesaSettlementTest` and related billing/staff tests, missing eTIMS fields in `TenantCatalogTest`, and platform admin tests).
- Laravel Pint reports pre-existing formatting differences in six legacy modified files (`SaleService.php`, `PharmacyService.php`, `PrintJobService.php`, `ProductLookupController.php`, `PosController.php`, `AgrovetController.php`) that were kept minimal to avoid noisy diffs.
