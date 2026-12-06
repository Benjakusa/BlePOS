# Testing and Verification Report

## Scope of Verification

This report records the verified checks executed after the universal inventory engine implementation (Phases 0 through 7 and static analysis cleanup).

## 1. Focused Inventory, Module & Isolation Test Suites

Executed with PHPUnit on SQLite `:memory:` (as configured in `phpunit.xml`):

- **Phase 0 (`InventoryPhase0StabilisationTest` — 7 tests):** Race-safe missing stock row creation on first receipt, concurrent last-item sale oversell prevention, distinct insufficient vs reserved stock error messages, idempotent/concurrent sale voiding, reusable-product availability reversal during void, pharmacy batch & prescription reversal on void, and deterministic ascending `product_id` lock ordering in batch updates.
- **Phase 1 (`InventoryPhase1LedgerAndCostingTest` — 4 tests):** Weighted average cost (`avg_cost`) recalculation and historical `cost_total` immutability across price changes, COGS posting from actual issue cost in `sale_items.cogs_total`, idempotent stock receipts/adjustments preventing duplicate movements, and `php artisan inventory:verify-ledger` detection of intact vs tampered ledgers.
- **Phase 2 (`InventoryPhase2ClassificationAndUnitsTest` — 4 tests):** Metric/packaging conversions via `UnitConverter`, cross-dimensional conversion rejection, purchase-in-kg / consume-in-g decimal precision (BCMath), and item type / consumption policy classification independence with `track_stock` backward compatibility.
- **Phase 3 (`InventoryPhase3RecipeEngineTest` — 3 tests):** Recipe creation and immutable activated `RecipeVersion` enforcement, BFS cycle detection preventing circular BOMs, and yield/wastage/base-unit requirement calculation + available servings estimation.
- **Phases 4 & 5 (`InventoryPhase4And5PosIntegrationTest` — 3 tests):** End-to-end Hotel Fish Stew multi-ingredient POS sale, grouped movements (`movement_group_id`), WAC COGS, and void reversal; M-Pesa pending sale component ingredient reservation (`sale_stock_reservations`); and manual consumption overrides plus `inventory.negative_stock` capability toggle.
- **Phase 6 (`InventoryPhase6ServiceConsumptionAndCapabilitiesTest` — 4 tests):** `GarageController::consumePart` using recipes & idempotency, `PrintJobService::consumeMaterials` & `cancel`, Salon service (`item_type = service`) with recipe vs `none` policy, and `TenantCapabilities` hybrid precedence overrides.
- **Phase 7 (`InventoryPhase7FrontendAndTenancyTest` — 4 tests):** Blade recipe CRUD & version activation workflow, inventory product classification/unit receive/movement views, and cross-tenant isolation on recipe and unit endpoints.

Combined with 12 existing inventory, POS, module, and tenant/shop isolation regression suites (`CorePosAndInventoryTest`, `TenantInventoryTest`, `PharmacyCheckoutSafetyTest`, `GarageModuleTest`, `PrintingModuleTest`, `TenantIsolationTest`, `AgrovetModuleTest`, `EnsureModuleEnabledTest`, `IndustryPosTerminalsTest`, `PharmacyDemoSeederTest`, `ShopIsolationTest`, and `TenantPosAndShiftTest`), the 19-suite verification run passed cleanly:
- **New Inventory Suites Alone:** `29 tests, 243 assertions` (all passed).
- **19-Suite Inventory & Regression Run:** `91 tests, 556 assertions` (all passed).

## 2. Static Analysis, Formatting & Asset Build

- **PHPStan (`./vendor/bin/phpstan analyse`):** Passed with `0` errors. Targeted level-5 analysis across `app/Enums/`, `InventoryService`, `UnitConverter`, `RecipeService`, `StockConsumptionResolver`, `TenantCapabilities`, `RecipeController`, and `VerifyInventoryLedger` also passed with `0` errors.
- **Laravel Pint (`./vendor/bin/pint --test`):** Passed on `RecipeController`, `InventoryController`, and all newly introduced classes. (Six pre-existing large modified files — `SaleService.php`, `PharmacyService.php`, `PrintJobService.php`, `ProductLookupController.php`, `PosController.php`, and `AgrovetController.php` — retain pre-existing style differences outside new lines.)
- **Frontend Build (`npm run build`):** Vite build completed cleanly (`built in 886ms`, exit code `0`, run before final PHPDoc/comment cleanups; Blade views did not change afterward).

## 3. Baseline Full-Suite Status & Database Driver Caveat

- An earlier full `./vendor/bin/phpunit` run prior to final PHPDoc/whitespace cleanup recorded `Tests: 429, Assertions: 3661, Errors: 24, Failures: 5`, all in pre-existing unrelated baseline tests (such as `TenantContextMissingException` in `PosMpesaSettlementTest`, `MpesaCredential`, `TenantSubscriptionPayment`, `TenantStaffAndRoleIsolation`, `PosProductImageAndStkPush`, missing eTIMS fields in `TenantCatalogTest`, and platform admin tests).
- **Concurrency test environment caveat:** Genuine multi-connection MySQL/PostgreSQL `SELECT ... FOR UPDATE` row-locking and deadlock-retry contention tests were not executed live in this environment because `pdo_pgsql` is not installed in PHP 8.3.37 and local MySQL socket/TCP access requires credentials unavailable here. These paths should be executed against MySQL or PostgreSQL in CI/staging.
